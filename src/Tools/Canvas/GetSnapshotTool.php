<?php

namespace Platform\Planner\Tools\Canvas;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;
use Platform\Planner\Models\PlannerProjectCanvasSnapshot;
use Platform\Planner\Tools\Canvas\Concerns\ResolvesCanvasTeam;
use Platform\Planner\Tools\Canvas\Concerns\ResolvesProjectCanvas;

class GetSnapshotTool implements ToolContract, ToolMetadataContract
{
    use ResolvesCanvasTeam;
    use ResolvesProjectCanvas;

    public function getName(): string
    {
        return 'planner.canvas.snapshot.GET';
    }

    public function getDescription(): string
    {
        return 'Ruft einen einzelnen Snapshot mit vollstaendigen Daten ab. ERFORDERLICH: snapshot_id.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'team_id' => [
                    'type' => 'integer',
                    'description' => 'Optional: Team-ID.',
                ],
                'snapshot_id' => [
                    'type' => 'integer',
                    'description' => 'ID des Snapshots (ERFORDERLICH).',
                ],
            ],
            'required' => ['snapshot_id'],
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            $resolved = $this->resolveTeam($arguments, $context);
            if ($resolved['error']) {
                return $resolved['error'];
            }
            $teamId = (int) $resolved['team_id'];

            $snapshotId = (int) ($arguments['snapshot_id'] ?? 0);
            if ($snapshotId <= 0) {
                return ToolResult::error('VALIDATION_ERROR', 'snapshot_id ist erforderlich.');
            }

            $snapshot = PlannerProjectCanvasSnapshot::query()
                ->whereHas('canvas', fn ($q) => $q->where('team_id', $teamId))
                ->find($snapshotId);

            if (!$snapshot) {
                return ToolResult::error('NOT_FOUND', 'Snapshot nicht gefunden (oder kein Zugriff).');
            }
            if ($authError = $this->authorizeCanvas($snapshot->canvas, $context, 'view')) {
                return $authError;
            }

            return ToolResult::success([
                'id' => $snapshot->id,
                'uuid' => $snapshot->uuid,
                'canvas_id' => $snapshot->canvas_id,
                'version' => $snapshot->version,
                'snapshot_data' => $snapshot->snapshot_data,
                'created_by_user_id' => $snapshot->created_by_user_id,
                'created_at' => $snapshot->created_at?->toISOString(),
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Laden des Snapshots: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'read_only' => true,
            'category' => 'read',
            'tags' => ['planner', 'canvas', 'snapshot', 'get'],
            'risk_level' => 'safe',
            'requires_auth' => true,
            'requires_team' => true,
            'idempotent' => true,
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'uuid' => ['type' => 'string'],
                    'canvas_id' => ['type' => 'integer'],
                    'version' => ['type' => 'integer'],
                    'snapshot_data' => ['type' => 'object', 'description' => 'Vollständiger serialisierter Canvas-Zustand dieser Version.'],
                    'created_by_user_id' => ['type' => ['integer', 'null']],
                    'created_at' => ['type' => ['string', 'null'], 'description' => 'ISO-8601.'],
                ],
            ],
        ];
    }
}
