<?php

namespace Platform\Planner\Tools;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolDependencyContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Contracts\DryRunnable;
use Platform\Planner\Enums\TaskStoryPoints;
use Platform\Planner\Models\PlannerProject;
use Platform\Planner\Models\PlannerProjectSlot;
use Platform\Planner\Models\PlannerTask;
use Platform\Organization\Services\StorePlannedTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Tool zum Erstellen von Aufgaben im Planner-Modul
 * 
 * Aufgaben können auf drei Arten erstellt werden:
 * 1. In einem Projekt-Slot (project_slot_id gesetzt) - strukturierte Aufgaben
 * 2. Im Projekt-Backlog (project_id gesetzt, project_slot_id null) - Backlog-Aufgaben
 * 3. Persönliche Aufgaben (project_id null, project_slot_id null) - persönliche Aufgaben des Users
 * 
 * LOOSE COUPLED: Definiert seine Dependencies selbst via ToolDependencyContract.
 */
class CreateTaskTool implements ToolContract, ToolDependencyContract, ToolMetadataContract, DryRunnable
{
    use \Platform\Planner\Tools\Concerns\ValidatesAssignee;
    public function getName(): string
    {
        return 'planner.tasks.POST';
    }

    public function getDescription(): string
    {
        return 'Erstellt eine neue Aufgabe. Parameter: title (required, string) - Titel der Aufgabe. project_id (optional, integer) - Projekt-ID. project_slot_id (optional, integer) - Slot-ID. description (optional, string) - Beschreibung. dod_items (optional, array) - Definition of Done als Array von {text, checked} Items. due_date (optional, date) - Fälligkeitsdatum. user_in_charge_id (optional, integer) - verantwortlicher User. WICHTIG: user_id wird automatisch auf den aktuellen User gesetzt. WICHTIG: user_in_charge_id wird ebenfalls automatisch auf den aktuellen User gesetzt, wenn nicht angegeben (auch ein explizit übergebenes user_in_charge_id=null unterdrückt das nicht — es gibt aktuell keine Möglichkeit, die Aufgabe ohne Verantwortlichen anzulegen).';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => [
                    'type' => 'string',
                    'description' => 'Titel der Aufgabe (ERFORDERLICH).'
                ],
                'description' => [
                    'type' => 'string',
                    'description' => 'Optional: Beschreibung der Aufgabe.'
                ],
                'dod' => [
                    'type' => 'string',
                    'description' => 'Optional: Definition of Done (DoD) als JSON-String. Format: [{"text": "Kriterium 1", "checked": false}, {"text": "Kriterium 2", "checked": false}]. Alternativ kann auch ein einfacher String (z.B. "- Punkt 1\n- Punkt 2") übergeben werden, der automatisch konvertiert wird.'
                ],
                'dod_items' => [
                    'type' => 'array',
                    'description' => 'Optional: Definition of Done als Array von Items (Alternative zu dod-String). Jedes Item hat "text" (required) und "checked" (optional, default: false).',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'text' => ['type' => 'string', 'description' => 'Text des DoD-Kriteriums'],
                            'checked' => ['type' => 'boolean', 'description' => 'Ob das Kriterium erfüllt ist (default: false)']
                        ],
                        'required' => ['text']
                    ]
                ],
                'due_date' => [
                    'type' => 'string',
                    'description' => 'Optional: Fälligkeitsdatum im Format YYYY-MM-DD oder ISO 8601 (z.B. "2025-01-20" oder "2025-01-20T10:00:00Z").'
                ],
                'project_id' => [
                    'type' => 'integer',
                    'description' => 'Optional: ID des Projekts. Wenn angegeben, wird die Aufgabe dem Projekt zugeordnet (Backlog, wenn project_slot_id fehlt). Wenn nicht angegeben, wird eine persönliche Aufgabe erstellt. Nutze "planner.projects.GET" um Projekte zu finden.'
                ],
                'project_slot_id' => [
                    'type' => 'integer',
                    'description' => 'Optional: ID des Projekt-Slots. Wenn angegeben, wird die Aufgabe dem Slot zugeordnet. project_id muss dann auch gesetzt sein. Nutze "planner.project_slots.GET" um Slots zu finden.'
                ],
                'task_group_id' => [
                    'type' => 'integer',
                    'description' => 'Optional: persönliche Spalte von "Meine Aufgaben" (eigene Task-Gruppe). Siehe "planner.task_groups.GET".'
                ],
                'user_in_charge_id' => [
                    'type' => 'integer',
                    'description' => 'Optional: ID des Users, der für die Aufgabe zuständig ist. Wenn nicht angegeben (oder explizit null), wird der aktuelle User verwendet. Nutze "core.users.list" um Users zu finden.'
                ],
                'planned_minutes' => [
                    'type' => 'integer',
                    'description' => 'Optional: Geplante Minuten für die Aufgabe.'
                ],
                'story_points' => [
                    'type' => 'string',
                    'description' => 'Optional: Story Points (xs|s|m|l|xl|xxl). Setze auf null/""/0 um zu entfernen.',
                    'enum' => ['xs', 's', 'm', 'l', 'xl', 'xxl'],
                ],
                'storyPoints' => [
                    'type' => 'string',
                    'description' => 'Alias für story_points.',
                    'enum' => ['xs', 's', 'm', 'l', 'xl', 'xxl'],
                ],
            ],
            'required' => ['title']
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            // Validierung
            if (empty($arguments['title'])) {
                return ToolResult::error('VALIDATION_ERROR', 'Titel ist erforderlich');
            }

            // Backward compatible: allow "storyPoints" as alias for "story_points"
            if (!array_key_exists('story_points', $arguments) && array_key_exists('storyPoints', $arguments)) {
                $arguments['story_points'] = $arguments['storyPoints'];
            }

            // Projekt prüfen (wenn angegeben)
            $project = null;
            if (!empty($arguments['project_id'])) {
                $project = PlannerProject::withStale()->find($arguments['project_id']);
                if (!$project) {
                    return ToolResult::error('PROJECT_NOT_FOUND', 'Das angegebene Projekt wurde nicht gefunden. Nutze "planner.projects.GET" um alle verfügbaren Projekte zu sehen.');
                }

                // Policy: Task erstellen mit Projekt
                try {
                    Gate::forUser($context->user)->authorize('create', [PlannerTask::class, $project]);
                } catch (AuthorizationException $e) {
                    return ToolResult::error('ACCESS_DENIED', 'Du darfst in diesem Projekt keine Aufgaben erstellen (Policy).');
                }
            }

            // Slot prüfen (wenn angegeben)
            $slot = null;
            if (!empty($arguments['project_slot_id'])) {
                $slot = PlannerProjectSlot::find($arguments['project_slot_id']);
                if (!$slot) {
                    return ToolResult::error('SLOT_NOT_FOUND', 'Der angegebene Slot wurde nicht gefunden. Nutze "planner.project_slots.GET" um alle verfügbaren Slots zu sehen.');
                }

                // Prüfe, ob Slot zum Projekt gehört (wenn project_id auch gesetzt ist)
                if ($project && $slot->project_id !== $project->id) {
                    return ToolResult::error('SLOT_MISMATCH', 'Der angegebene Slot gehört nicht zum angegebenen Projekt.');
                }

                // Wenn project_slot_id gesetzt ist, aber project_id fehlt, hole es vom Slot
                if (!$project) {
                    $project = $slot->project;
                }
            }

            // Policy: persönliche Task erstellen (ohne Projekt) oder erneut absichern nach Slot->Project Resolving
            try {
                Gate::forUser($context->user)->authorize('create', [PlannerTask::class, $project]);
            } catch (AuthorizationException $e) {
                return ToolResult::error('ACCESS_DENIED', $project
                    ? 'Du darfst in diesem Projekt keine Aufgaben erstellen (Policy).'
                    : 'Du darfst keine Aufgaben erstellen (Policy).'
                );
            }

            // Fälligkeitsdatum parsen
            $dueDate = null;
            if (!empty($arguments['due_date'])) {
                try {
                    $dueDate = Carbon::parse($arguments['due_date']);
                } catch (\Exception $e) {
                    return ToolResult::error('INVALID_DATE', 'Ungültiges Datumsformat. Verwende YYYY-MM-DD oder ISO 8601 (z.B. "2025-01-20").');
                }
            }

            // Story points normalisieren/validieren (damit der Enum-Cast nie knallt)
            $storyPointsValue = null;
            if (array_key_exists('story_points', $arguments)) {
                $sp = $arguments['story_points'];
                if (is_string($sp)) {
                    $sp = trim($sp);
                }
                if ($sp === null || $sp === '' || $sp === 'null' || $sp === 0 || $sp === '0') {
                    $storyPointsValue = null;
                } else {
                    $normalized = strtolower((string)$sp);
                    $enum = TaskStoryPoints::tryFrom($normalized);
                    if (!$enum) {
                        return ToolResult::error(
                            'VALIDATION_ERROR',
                            'Ungültige story_points. Erlaubt: xs|s|m|l|xl|xxl (oder null/""/0 zum Entfernen).'
                        );
                    }
                    $storyPointsValue = $enum->value;
                }
            }

            // Team bestimmen: aus Projekt oder Context
            $teamId = $project?->team_id ?? $context->team?->id;
            if (!$teamId) {
                return ToolResult::error('MISSING_TEAM', 'Kein Team gefunden. Persönliche Aufgaben benötigen ein Team im Kontext.');
            }

            // User in Charge bestimmen — ?? fängt auch ein explizit übergebenes null ab,
            // d.h. "keinen Verantwortlichen setzen" ist über die API aktuell nicht möglich.
            $userInChargeId = $arguments['user_in_charge_id'] ?? $context->user->id;
            if ($err = $this->assigneeError((int) $userInChargeId, (int) $teamId)) {
                return $err;
            }

            $taskGroupId = null;
            if (!empty($arguments['task_group_id'])) {
                $group = \Platform\Planner\Models\PlannerTaskGroup::where('user_id', $context->user->id)->find((int) $arguments['task_group_id']);
                if (!$group) {
                    return ToolResult::error('TASK_GROUP_NOT_FOUND', 'Spalte nicht gefunden oder gehört nicht dir. Nutze "planner.task_groups.GET".');
                }
                $taskGroupId = $group->id;
            }

            // Order berechnen (neue Aufgabe kommt an den Anfang)
            $order = null;
            $projectSlotOrder = 0; // Default für Backlog-Aufgaben (ohne Slot)
            
            if ($slot) {
                // Order innerhalb des Slots - neue Aufgabe kommt an den Anfang
                $minOrder = PlannerTask::where('project_slot_id', $slot->id)
                    ->min('project_slot_order') ?? 0;
                $projectSlotOrder = $minOrder - 1; // Kann auch negativ sein
                $order = $projectSlotOrder;
            } else {
                // Order für Backlog oder persönliche Aufgaben - neue Aufgabe kommt an den Anfang
                $minOrder = PlannerTask::where('project_id', $project?->id)
                    ->whereNull('project_slot_id')
                    ->min('order') ?? 0;
                $order = $minOrder - 1; // Kann auch negativ sein
                // project_slot_order bleibt 0 für Backlog-Aufgaben (ohne Slot)
            }

            // Handle project_slot_id: Wenn 0 oder leer, setze auf null (Backlog)
            $projectSlotId = null;
            if (!empty($arguments['project_slot_id']) && $arguments['project_slot_id'] !== 0) {
                $projectSlotId = $arguments['project_slot_id'];
            } elseif ($slot) {
                $projectSlotId = $slot->id;
            }

            // DoD vor dem Create normalisieren — dod_items hat Vorrang vor dod (String)
            $dodValue = null;
            if (isset($arguments['dod_items']) && is_array($arguments['dod_items'])) {
                $dodItems = array_values(array_filter(array_map(function ($item) {
                    if (!is_array($item) || empty(trim($item['text'] ?? ''))) {
                        return null;
                    }
                    return [
                        'text' => trim($item['text']),
                        'checked' => (bool)($item['checked'] ?? false),
                    ];
                }, $arguments['dod_items'])));

                if (!empty($dodItems)) {
                    $dodValue = json_encode($dodItems, JSON_UNESCAPED_UNICODE);
                }
            } elseif (isset($arguments['dod'])) {
                $dodValue = $arguments['dod'];
            }

            // Aufgabe erstellen — description und dod laufen ueber den EncryptedString-Cast
            // direkt beim setAttribute waehrend mass-assignment.
            $task = PlannerTask::create([
                'title' => $arguments['title'],
                'description' => $arguments['description'] ?? null,
                'dod' => $dodValue,
                'due_date' => $dueDate,
                'project_id' => $project?->id,
                'project_slot_id' => $projectSlotId, // null für Backlog, Slot-ID für Slot-Aufgaben
                'task_group_id' => $taskGroupId,
                'user_id' => $context->user->id,
                'user_in_charge_id' => $userInChargeId,
                'team_id' => $teamId,
                'story_points' => $storyPointsValue,
                'order' => $order,
                'project_slot_order' => $projectSlotOrder, // 0 für Backlog, >0 für Slot-Aufgaben
            ]);

            // Soll-Zeit über zentrales System speichern
            if (!empty($arguments['planned_minutes']) && (int) $arguments['planned_minutes'] > 0) {
                app(StorePlannedTime::class)->store([
                    'team_id' => $teamId,
                    'user_id' => $context->user->id,
                    'context_type' => PlannerTask::class,
                    'context_id' => $task->id,
                    'planned_minutes' => (int) $arguments['planned_minutes'],
                    'note' => null,
                    'is_active' => true,
                ]);
            }

            // Response zusammenstellen
            $response = [
                'id' => $task->id,
                'uuid' => $task->uuid,
                'title' => $task->title,
                'description' => $task->description,
                'dod' => $task->dod,
                'dod_items' => $task->dod_items, // Geparste DoD-Items als Array
                'dod_progress' => $task->dod_progress, // {total, checked, percentage, isComplete}
                'due_date' => $task->due_date?->toIso8601String(),
                'project_id' => $task->project_id,
                'project_name' => $project?->name,
                'project_slot_id' => $task->project_slot_id,
                'project_slot_name' => $slot?->name,
                'user_id' => $task->user_id, // Der User, der die Aufgabe ursprünglich erstellt hat (read-only)
                'user_in_charge_id' => $task->user_in_charge_id,
                'is_personal' => $task->project_id === null,
                'created_at' => $task->created_at->toIso8601String(),
            ];

            // Message basierend auf Typ
            if ($slot) {
                $message = "Aufgabe '{$task->title}' erfolgreich im Slot '{$slot->name}' des Projekts '{$project->name}' erstellt.";
            } elseif ($project) {
                $message = "Aufgabe '{$task->title}' erfolgreich im Backlog des Projekts '{$project->name}' erstellt.";
            } else {
                $message = "Persönliche Aufgabe '{$task->title}' erfolgreich erstellt.";
            }

            $response['message'] = $message;

            return ToolResult::success($response);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Erstellen der Aufgabe: ' . $e->getMessage());
        }
    }

    /**
     * Seiteneffektfreier Probelauf (Slice 6, #7/#8 — erster dry_run-Opt-in).
     *
     * Spiegelt die read-only-Vorbedingungen von execute(), schreibt aber NICHTS:
     * kein PlannerTask::create (→ keine Observer, kein `created`→notifyAssignment→Inbox,
     * kein ItemDelivered-Event), kein StorePlannedTime. Darum bewusst `native` statt
     * `transactional`: der Create-Pfad hat Außenwirkung (Inbox-Zustellung bei Zuweisung
     * an andere), die ein Transaktions-Rollback nicht zurücknähme. Liefert eine Vorschau
     * der Aufgabe, die entstünde; ein ungültiger Aufruf wirft (→ kein Token geprägt).
     *
     * Hinweis: spiegelt die Prüf-/Auflöse-Logik von execute() — bei Änderungen dort mitziehen.
     */
    public function dryRun(array $arguments, ToolContext $context): array
    {
        if (empty($arguments['title'])) {
            throw new \RuntimeException('Titel ist erforderlich.');
        }

        if (!array_key_exists('story_points', $arguments) && array_key_exists('storyPoints', $arguments)) {
            $arguments['story_points'] = $arguments['storyPoints'];
        }

        // Projekt + Policy
        $project = null;
        if (!empty($arguments['project_id'])) {
            $project = PlannerProject::withStale()->find($arguments['project_id']);
            if (!$project) {
                throw new \RuntimeException('Projekt nicht gefunden (planner.projects.GET nutzen).');
            }
            $this->assertCanCreate($context, $project);
        }

        // Slot + Konsistenz
        $slot = null;
        if (!empty($arguments['project_slot_id'])) {
            $slot = PlannerProjectSlot::find($arguments['project_slot_id']);
            if (!$slot) {
                throw new \RuntimeException('Slot nicht gefunden (planner.project_slots.GET nutzen).');
            }
            if ($project && $slot->project_id !== $project->id) {
                throw new \RuntimeException('Slot gehört nicht zum angegebenen Projekt.');
            }
            if (!$project) {
                $project = $slot->project;
            }
        }
        $this->assertCanCreate($context, $project);

        // Fälligkeitsdatum
        $dueDate = null;
        if (!empty($arguments['due_date'])) {
            try {
                $dueDate = Carbon::parse($arguments['due_date']);
            } catch (\Exception $e) {
                throw new \RuntimeException('Ungültiges Datumsformat (YYYY-MM-DD oder ISO 8601).');
            }
        }

        // Story Points
        $storyPointsValue = null;
        if (array_key_exists('story_points', $arguments)) {
            $sp = $arguments['story_points'];
            if (is_string($sp)) {
                $sp = trim($sp);
            }
            if ($sp === null || $sp === '' || $sp === 'null' || $sp === 0 || $sp === '0') {
                $storyPointsValue = null;
            } else {
                $enum = TaskStoryPoints::tryFrom(strtolower((string) $sp));
                if (!$enum) {
                    throw new \RuntimeException('Ungültige story_points. Erlaubt: xs|s|m|l|xl|xxl.');
                }
                $storyPointsValue = $enum->value;
            }
        }

        // Team + Verantwortlicher
        $teamId = $project?->team_id ?? $context->team?->id;
        if (!$teamId) {
            throw new \RuntimeException('Kein Team gefunden. Persönliche Aufgaben benötigen ein Team im Kontext.');
        }
        $userInChargeId = $arguments['user_in_charge_id'] ?? $context->user->id;
        if ($this->assigneeError((int) $userInChargeId, (int) $teamId)) {
            throw new \RuntimeException('Ungültiger Verantwortlicher (user_in_charge_id) für dieses Team.');
        }

        $willHandoff = ((int) $userInChargeId !== (int) ($context->user->id ?? 0));

        return [
            'would_create' => 'planner.tasks.POST',
            'task' => [
                'title' => $arguments['title'],
                'description' => $arguments['description'] ?? null,
                'project_id' => $project?->id,
                'project_name' => $project?->name,
                'project_slot_id' => $slot?->id,
                'project_slot_name' => $slot?->name,
                'team_id' => (int) $teamId,
                'user_in_charge_id' => (int) $userInChargeId,
                'story_points' => $storyPointsValue,
                'due_date' => $dueDate?->toIso8601String(),
                'planned_minutes' => isset($arguments['planned_minutes']) ? (int) $arguments['planned_minutes'] : null,
                'is_personal' => $project?->id === null,
            ],
            'effects' => array_values(array_filter([
                'Neue Aufgabe wird angelegt.',
                $willHandoff ? 'Zuweisung an eine andere Person → Posteingang-Zustellung beim neuen Inhaber.' : null,
                (isset($arguments['planned_minutes']) && (int) $arguments['planned_minutes'] > 0) ? 'Geplante Zeit wird erfasst.' : null,
            ])),
            'note' => 'Simuliert — nichts gespeichert.',
        ];
    }

    /**
     * Read-only-Policy-Check (wie in execute()), wirft bei fehlender Berechtigung.
     */
    private function assertCanCreate(ToolContext $context, ?PlannerProject $project): void
    {
        try {
            Gate::forUser($context->user)->authorize('create', [PlannerTask::class, $project]);
        } catch (AuthorizationException $e) {
            throw new \RuntimeException($project
                ? 'Keine Berechtigung, in diesem Projekt Aufgaben zu erstellen (Policy).'
                : 'Keine Berechtigung, Aufgaben zu erstellen (Policy).');
        }
    }

    /**
     * Definiert die Dependencies dieses Tools (loose coupled)
     */
    public function getDependencies(): array
    {
        return [
            'required_fields' => [],
            'dependencies' => [
                [
                    'tool_name' => 'planner.projects.GET',
                    'condition' => function(array $arguments, ToolContext $context): bool {
                        // Wenn project_id erwähnt wird, aber nicht gesetzt ist, hole Projekte
                        // (Wir können nicht direkt prüfen, ob der User ein Projekt erwähnt hat,
                        // daher lassen wir die LLM entscheiden, wann sie das Tool aufruft)
                        return false; // Keine automatische Dependency - LLM entscheidet
                    },
                    'args' => function(array $arguments, ToolContext $context): array {
                        return [];
                    },
                    'merge_result' => function(string $mainToolName, ToolResult $depResult, array $arguments): ?array {
                        return $arguments;
                    }
                ],
                [
                    'tool_name' => 'planner.project_slots.GET',
                    'condition' => function(array $arguments, ToolContext $context): bool {
                        // Wenn project_slot_id erwähnt wird, aber nicht gesetzt ist
                        return false; // Keine automatische Dependency - LLM entscheidet
                    },
                    'args' => function(array $arguments, ToolContext $context): array {
                        return ['project_id' => $arguments['project_id'] ?? null];
                    },
                    'merge_result' => function(string $mainToolName, ToolResult $depResult, array $arguments): ?array {
                        return $arguments;
                    }
                ]
            ]
        ];
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'action',
            'tags' => ['planner', 'tasks', 'post'],
            'read_only' => false,
            'requires_auth' => true,
            'requires_team' => false,
            'risk_level' => 'write',
            'idempotent' => false,
        ];
    }
}
