<?php

namespace Platform\Planner\Tools;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;
use Platform\Planner\Models\PlannerProject;
use Platform\Planner\Models\PlannerProjectSnapshot;

/**
 * GET den letzten Snapshot eines Projekts inkl. Sub-Daten (slots/frogs/people).
 * Optional taken_on=YYYY-MM-DD um einen historischen Snapshot zu holen.
 * Rein lesend — zum Erzwingen eines neuen Snapshots siehe planner.project_snapshots.POST.
 */
class GetProjectSnapshotTool implements ToolContract, ToolMetadataContract
{
    public function getName(): string
    {
        return 'planner.project_snapshots.GET';
    }

    public function getDescription(): string
    {
        return 'Holt den juengsten Snapshot eines Projekts (oder einen historischen via taken_on) inkl. Health-Ampel, Score, Confidence, Sub-Daten (Slot-Breakdown, Top-5-Froesche, Person-Workload). Rein lesend, kein Nebeneffekt. Um einen neuen Snapshot zu erzwingen, nutze planner.project_snapshots.POST.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'project_id' => [
                    'type' => 'integer',
                    'description' => 'Projekt-ID (ERFORDERLICH). Nutze planner.projects.GET um Projekte zu finden.',
                ],
                'taken_on' => [
                    'type' => 'string',
                    'description' => 'Optional: historischer Stichtag im Format YYYY-MM-DD. Default: juengster Snapshot.',
                ],
            ],
            'required' => ['project_id'],
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            if (!$context->user) {
                return ToolResult::error('AUTH_ERROR', 'Kein User im Kontext.');
            }
            if (empty($arguments['project_id'])) {
                return ToolResult::error('VALIDATION_ERROR', 'project_id ist erforderlich.');
            }

            $project = PlannerProject::find($arguments['project_id']);
            if (!$project) {
                return ToolResult::error('PROJECT_NOT_FOUND', 'Projekt nicht gefunden.');
            }

            try {
                Gate::forUser($context->user)->authorize('view', $project);
            } catch (AuthorizationException $e) {
                return ToolResult::error('ACCESS_DENIED', 'Kein Lesezugriff auf das Projekt.');
            }

            $query = PlannerProjectSnapshot::where('project_id', $project->id);
            if (!empty($arguments['taken_on'])) {
                $query->whereDate('taken_on', $arguments['taken_on']);
            }
            $snapshot = $query->orderByDesc('taken_on')->first();

            if (!$snapshot) {
                return ToolResult::success([
                    'project_id' => $project->id,
                    'snapshot' => null,
                    'message' => 'Noch kein Snapshot vorhanden. Nutze planner.project_snapshots.POST um den ersten zu erstellen.',
                ]);
            }

            $snapshot->load(['slots', 'frogs', 'people']);

            return ToolResult::success([
                'project_id' => $project->id,
                'project_title' => $project->title,
                'snapshot' => $this->serializeSnapshot($snapshot),
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler: ' . $e->getMessage());
        }
    }

    public static function serializeSnapshot(PlannerProjectSnapshot $s): array
    {
        return [
            'id' => $s->id,
            'uuid' => $s->uuid,
            'taken_at' => $s->taken_at?->toIso8601String(),
            'taken_on' => $s->taken_on?->toDateString(),
            'trigger' => $s->trigger,
            'frozen_context' => [
                'team_id' => $s->team_id,
                'kind' => $s->kind,
                'status' => $s->status,
                'color' => $s->color,
            ],
            'tasks' => [
                'total' => $s->tasks_total,
                'open' => $s->tasks_open,
                'done' => $s->tasks_done,
                'overdue' => $s->tasks_overdue,
                'frog' => $s->tasks_frog,
                'postponed' => $s->tasks_postponed,
            ],
            'story_points' => [
                'total' => $s->story_points_total,
                'open' => $s->story_points_open,
                'done' => $s->story_points_done,
            ],
            'minutes' => [
                'planned' => $s->minutes_planned,
                'logged' => $s->minutes_logged,
                'billed' => $s->minutes_billed,
                'unbilled' => $s->minutes_unbilled,
            ],
            'budget' => [
                'amount' => $s->budget_amount ? (float) $s->budget_amount : null,
                'hourly_rate' => $s->hourly_rate ? (float) $s->hourly_rate : null,
                'currency' => $s->currency,
                'used_euro' => $s->budget_used_euro ? (float) $s->budget_used_euro : null,
            ],
            'schedule' => [
                'planned_start' => $s->planned_start?->toDateString(),
                'planned_end' => $s->planned_end?->toDateString(),
                'days_to_planned_end' => $s->days_to_planned_end,
            ],
            'canvas' => [
                'score' => $s->canvas_score,
                'color' => $s->canvas_color,
                'completeness_percent' => $s->canvas_completeness_percent ? (float) $s->canvas_completeness_percent : null,
                'filled_blocks' => $s->canvas_filled_blocks,
                'total_blocks' => $s->canvas_total_blocks,
                'risk_count' => $s->canvas_risk_count,
                'overdue_milestones' => $s->canvas_overdue_milestones,
            ],
            'health' => [
                'score' => $s->health_score,
                'color' => $s->health_color,
                'worst_axis' => $s->worst_axis,
                'axis_scores' => $s->axis_scores,
            ],
            'confidence' => [
                'score' => $s->confidence_score,
                'reason' => $s->confidence_reason,
            ],
            'movement' => [
                'prev_snapshot_id' => $s->prev_snapshot_id,
                'delta_health_score' => $s->delta_health_score,
                'delta_canvas_score' => $s->delta_canvas_score,
                'delta_tasks_done' => $s->delta_tasks_done,
                'last_movement_at' => $s->last_movement_at?->toIso8601String(),
            ],
            'slots' => $s->slots->map(fn ($x) => [
                'slot_id' => $x->slot_id,
                'name' => $x->slot_name,
                'order' => $x->slot_order,
                'open' => $x->open_tasks,
                'done' => $x->done_tasks,
                'total' => $x->total_tasks,
            ])->all(),
            'frogs' => $s->frogs->map(fn ($x) => [
                'task_id' => $x->task_id,
                'task_uuid' => $x->task_uuid,
                'title' => $x->task_title,
                'due_date' => $x->due_date?->toIso8601String(),
                'is_overdue' => $x->is_overdue,
                'postpone_count' => $x->postpone_count,
                'story_points' => $x->story_points,
                'rank' => $x->rank,
            ])->all(),
            'people' => $s->people->map(fn ($x) => [
                'user_id' => $x->user_id,
                'name' => $x->user_name,
                'open_tasks' => $x->open_tasks,
                'done_tasks' => $x->done_tasks,
                'sp_open' => $x->sp_open,
                'sp_done' => $x->sp_done,
                'overdue_tasks' => $x->overdue_tasks,
            ])->all(),
        ];
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'query',
            'tags' => ['planner', 'project', 'snapshot', 'health', 'get'],
            'read_only' => true,
            'requires_auth' => true,
            'requires_team' => false,
            'risk_level' => 'safe',
            'idempotent' => true,
            'output_schema' => [
                'type' => 'object',
                'description' => 'Ohne vorhandenen Snapshot: {project_id, snapshot: null, message}. Sonst project_id, project_title und das serialisierte snapshot-Objekt.',
                'properties' => [
                    'project_id' => ['type' => 'integer'],
                    'project_title' => ['type' => 'string'],
                    'message' => ['type' => 'string'],
                    'snapshot' => ['type' => ['object', 'null'], 'properties' => [
                        'id' => ['type' => 'integer'],
                        'uuid' => ['type' => 'string'],
                        'taken_at' => ['type' => ['string', 'null']],
                        'taken_on' => ['type' => ['string', 'null']],
                        'trigger' => ['type' => ['string', 'null']],
                        'frozen_context' => ['type' => 'object', 'properties' => [
                            'team_id' => ['type' => ['integer', 'null']],
                            'kind' => ['type' => ['string', 'null']],
                            'status' => ['type' => ['string', 'null']],
                            'color' => ['type' => ['string', 'null']],
                        ]],
                        'tasks' => ['type' => 'object', 'properties' => [
                            'total' => ['type' => ['integer', 'null']],
                            'open' => ['type' => ['integer', 'null']],
                            'done' => ['type' => ['integer', 'null']],
                            'overdue' => ['type' => ['integer', 'null']],
                            'frog' => ['type' => ['integer', 'null']],
                            'postponed' => ['type' => ['integer', 'null']],
                        ]],
                        'story_points' => ['type' => 'object', 'properties' => [
                            'total' => ['type' => ['number', 'null']],
                            'open' => ['type' => ['number', 'null']],
                            'done' => ['type' => ['number', 'null']],
                        ]],
                        'minutes' => ['type' => 'object', 'properties' => [
                            'planned' => ['type' => ['integer', 'null']],
                            'logged' => ['type' => ['integer', 'null']],
                            'billed' => ['type' => ['integer', 'null']],
                            'unbilled' => ['type' => ['integer', 'null']],
                        ]],
                        'budget' => ['type' => 'object', 'properties' => [
                            'amount' => ['type' => ['number', 'null']],
                            'hourly_rate' => ['type' => ['number', 'null']],
                            'currency' => ['type' => ['string', 'null']],
                            'used_euro' => ['type' => ['number', 'null']],
                        ]],
                        'schedule' => ['type' => 'object', 'properties' => [
                            'planned_start' => ['type' => ['string', 'null']],
                            'planned_end' => ['type' => ['string', 'null']],
                            'days_to_planned_end' => ['type' => ['integer', 'null']],
                        ]],
                        'canvas' => ['type' => 'object', 'properties' => [
                            'score' => ['type' => ['number', 'null']],
                            'color' => ['type' => ['string', 'null']],
                            'completeness_percent' => ['type' => ['number', 'null']],
                            'filled_blocks' => ['type' => ['integer', 'null']],
                            'total_blocks' => ['type' => ['integer', 'null']],
                            'risk_count' => ['type' => ['integer', 'null']],
                            'overdue_milestones' => ['type' => ['integer', 'null']],
                        ]],
                        'health' => ['type' => 'object', 'properties' => [
                            'score' => ['type' => ['number', 'null']],
                            'color' => ['type' => ['string', 'null']],
                            'worst_axis' => ['type' => ['string', 'null']],
                            'axis_scores' => ['type' => ['object', 'null']],
                        ]],
                        'confidence' => ['type' => 'object', 'properties' => [
                            'score' => ['type' => ['number', 'null']],
                            'reason' => ['type' => ['string', 'null']],
                        ]],
                        'movement' => ['type' => 'object', 'properties' => [
                            'prev_snapshot_id' => ['type' => ['integer', 'null']],
                            'delta_health_score' => ['type' => ['number', 'null']],
                            'delta_canvas_score' => ['type' => ['number', 'null']],
                            'delta_tasks_done' => ['type' => ['integer', 'null']],
                            'last_movement_at' => ['type' => ['string', 'null']],
                        ]],
                        'slots' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'slot_id' => ['type' => ['integer', 'null']],
                            'name' => ['type' => ['string', 'null']],
                            'order' => ['type' => ['integer', 'null']],
                            'open' => ['type' => ['integer', 'null']],
                            'done' => ['type' => ['integer', 'null']],
                            'total' => ['type' => ['integer', 'null']],
                        ]]],
                        'frogs' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'task_id' => ['type' => ['integer', 'null']],
                            'task_uuid' => ['type' => ['string', 'null']],
                            'title' => ['type' => ['string', 'null']],
                            'due_date' => ['type' => ['string', 'null']],
                            'is_overdue' => ['type' => ['boolean', 'null']],
                            'postpone_count' => ['type' => ['integer', 'null']],
                            'story_points' => ['type' => ['number', 'null']],
                            'rank' => ['type' => ['integer', 'null']],
                        ]]],
                        'people' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'user_id' => ['type' => ['integer', 'null']],
                            'name' => ['type' => ['string', 'null']],
                            'open_tasks' => ['type' => ['integer', 'null']],
                            'done_tasks' => ['type' => ['integer', 'null']],
                            'sp_open' => ['type' => ['number', 'null']],
                            'sp_done' => ['type' => ['number', 'null']],
                            'overdue_tasks' => ['type' => ['integer', 'null']],
                        ]]],
                    ]],
                ],
            ],
        ];
    }
}
