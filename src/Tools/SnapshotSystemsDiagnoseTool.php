<?php

namespace Platform\Planner\Tools;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;

/**
 * Diagnose fuer die naechtlichen Health-Snapshot-Systeme.
 *
 * Prueft alle drei Snapshot-Systeme (Planner-Projekte, Helpdesk-Boards,
 * Dev-Packages) einheitlich ueber ihre gemeinsame HealthSnapshotSchema-Basis
 * (taken_on, taken_at, trigger, team_id) und beantwortet die Frage:
 * "Laeuft der naechtliche Snapshot-Cron ueberhaupt?"
 *
 * Read-only. Standardmaessig global (ueber alle Teams), da der Cron fuer
 * alle Teams schreibt — der wahrste Indikator, ob der Scheduler lebt.
 */
class SnapshotSystemsDiagnoseTool implements ToolContract, ToolMetadataContract
{
    /** @var array<int, array<string, string>> */
    private const SYSTEMS = [
        [
            'key' => 'planner_projects',
            'table' => 'planner_project_snapshots',
            'entity_table' => 'planner_projects',
            'command' => 'planner:build-project-snapshots',
            'scheduled_at' => '03:00 taeglich',
            // Modell nutzt SoftDeletes -> deleted_at ist als "geloescht" zu werten
            'soft_deletes' => true,
        ],
        [
            'key' => 'helpdesk_boards',
            'table' => 'helpdesk_board_snapshots',
            'entity_table' => 'helpdesk_boards',
            'command' => 'helpdesk:build-board-snapshots',
            'scheduled_at' => '03:15 taeglich',
            // HelpdeskBoard nutzt KEIN SoftDeletes-Trait, obwohl die Tabelle eine
            // deleted_at-Spalte hat -> die App ignoriert deleted_at, also NICHT filtern.
            'soft_deletes' => false,
        ],
        [
            'key' => 'dev_packages',
            'table' => 'dev_package_snapshots',
            'entity_table' => 'dev_packages',
            'command' => 'dev:build-package-snapshots',
            'scheduled_at' => '03:30 taeglich',
            'soft_deletes' => true,
        ],
    ];

    public function getName(): string
    {
        return 'planner.snapshot_systems.diagnose';
    }

    public function getDescription(): string
    {
        return 'Diagnose der naechtlichen Health-Snapshot-Cronjobs (Planner-Projekte, Helpdesk-Boards, Dev-Packages). Zeigt pro System letzten Snapshot, Cron-Aktivitaet der letzten 7 Tage und ein Gesamturteil, ob der Scheduler laeuft. scope=team (default) oder scope=global (nur aggregierte Zaehler ueber alle Teams). days=N Fenster (default 7).';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'scope' => [
                    'type' => 'string',
                    'enum' => ['global', 'team'],
                    'description' => 'team = nur aktuelles Team (default). global = aggregierte Zaehler ueber alle Teams (bester Cron-Indikator, keine Inhalte).',
                ],
                'days' => [
                    'type' => 'integer',
                    'description' => 'Fenster fuer die Aktivitaets-Zaehlung in Tagen (1..90). Default 7.',
                ],
            ],
            'required' => [],
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            if (! $context->user) {
                return ToolResult::error('AUTH_ERROR', 'Kein User im Kontext.');
            }

            $scope = ($arguments['scope'] ?? 'team') === 'global' ? 'global' : 'team';
            $days = max(1, min(90, (int) ($arguments['days'] ?? 7)));

            $teamId = null;
            if ($scope === 'team') {
                $teamId = $context->team->id ?? null;
                if (! $teamId) {
                    return ToolResult::error('TEAM_REQUIRED', 'scope=team, aber kein Team im Kontext.');
                }
            }

            $today = Carbon::now()->toDateString();
            $windowFrom = Carbon::now()->subDays($days - 1)->toDateString();
            $yesterday = Carbon::now()->subDay()->toDateString();

            $results = [];
            $anySchedulerRecent = false;

            foreach (self::SYSTEMS as $sys) {
                if (! Schema::hasTable($sys['table'])) {
                    $results[$sys['key']] = [
                        'status' => 'missing_table',
                        'note' => "Tabelle {$sys['table']} existiert nicht (Modul nicht migriert/installiert?).",
                        'command' => $sys['command'],
                        'scheduled_at' => $sys['scheduled_at'],
                    ];
                    continue;
                }

                $base = DB::table($sys['table']);
                if ($teamId !== null) {
                    $base->where('team_id', $teamId);
                }

                $total = (clone $base)->count();
                $latestOn = (clone $base)->max('taken_on');
                $latestAt = (clone $base)->max('taken_at');

                // Cron-spezifische Signale
                $cronBase = (clone $base)->where('trigger', 'cron');
                $cronLatestOn = (clone $cronBase)->max('taken_on');
                $cronDaysInWindow = (clone $cronBase)
                    ->where('taken_on', '>=', $windowFrom)
                    ->distinct()
                    ->count('taken_on');

                $todayRows = (clone $base)->where('taken_on', $today)->count();

                // Erwartete aktive Entities (soft-delete-aware, falls Spalte existiert)
                $expected = null;
                if (Schema::hasTable($sys['entity_table'])) {
                    $eq = DB::table($sys['entity_table']);
                    // deleted_at nur beruecksichtigen, wenn das Modell wirklich SoftDeletes nutzt.
                    // (helpdesk_boards hat die Spalte, das Modell ignoriert sie aber.)
                    if (($sys['soft_deletes'] ?? false) && Schema::hasColumn($sys['entity_table'], 'deleted_at')) {
                        $eq->whereNull('deleted_at');
                    }
                    if ($teamId !== null && Schema::hasColumn($sys['entity_table'], 'team_id')) {
                        $eq->where('team_id', $teamId);
                    }
                    $expected = $eq->count();
                }

                $daysSinceCron = $cronLatestOn
                    ? Carbon::parse($cronLatestOn)->startOfDay()->diffInDays(Carbon::now()->startOfDay())
                    : null;

                // Verdict pro System
                if ($total === 0) {
                    $status = 'never_ran';
                } elseif ($cronLatestOn === null) {
                    $status = 'cron_never_ran'; // es gibt nur manuelle Snapshots
                } elseif (in_array($cronLatestOn, [$today, $yesterday], true)) {
                    $status = 'ok';
                    $anySchedulerRecent = true;
                } else {
                    $status = 'stale';
                }

                $results[$sys['key']] = [
                    'status' => $status,
                    'command' => $sys['command'],
                    'scheduled_at' => $sys['scheduled_at'],
                    'total_snapshots' => $total,
                    'latest_taken_on' => $latestOn,
                    'latest_taken_at' => $latestAt,
                    'cron_latest_taken_on' => $cronLatestOn,
                    'days_since_last_cron' => $daysSinceCron,
                    "cron_days_in_last_{$days}d" => $cronDaysInWindow,
                    'expected_days_in_window' => $days,
                    'today_snapshots' => $todayRows,
                    'active_entities' => $expected,
                    'today_coverage' => ($expected && $expected > 0)
                        ? round($todayRows / $expected * 100) . '%'
                        : null,
                ];
            }

            // Gesamturteil
            if ($anySchedulerRecent) {
                $overall = 'scheduler_alive';
                $summary = 'Mindestens ein Snapshot-System hat heute/gestern einen Cron-Snapshot — der Scheduler laeuft.';
            } else {
                $tables = array_filter(self::SYSTEMS, fn ($s) => Schema::hasTable($s['table']));
                $overall = count($tables) === 0 ? 'no_tables' : 'scheduler_likely_down';
                $summary = $overall === 'no_tables'
                    ? 'Keine Snapshot-Tabellen gefunden.'
                    : 'KEIN System hat einen Cron-Snapshot von heute oder gestern. Der naechtliche Scheduler (php artisan schedule:run) laeuft vermutlich nicht. Pruefen: crontab -l | grep schedule:run und storage/logs/*-snapshots.log.';
            }

            return ToolResult::success([
                'scope' => $scope,
                'team_id' => $teamId,
                'checked_at' => Carbon::now()->toDateTimeString(),
                'window_days' => $days,
                'overall' => $overall,
                'summary' => $summary,
                'systems' => $results,
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'query',
            'tags' => ['planner', 'helpdesk', 'dev', 'snapshot', 'diagnose', 'ops', 'cron', 'health'],
            'read_only' => true,
            'requires_auth' => true,
            'requires_team' => false,
            'risk_level' => 'safe',
            'idempotent' => true,
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'scope' => ['type' => 'string', 'description' => 'global | team'],
                    'team_id' => ['type' => ['integer', 'null']],
                    'checked_at' => ['type' => 'string'],
                    'window_days' => ['type' => 'integer'],
                    'overall' => ['type' => 'string', 'description' => 'z.B. ok | scheduler_likely_down | no_tables'],
                    'summary' => ['type' => 'string'],
                    'systems' => [
                        'type' => 'object',
                        'description' => 'Map Systemschlüssel (planner_projects, helpdesk_boards, dev_packages) => Diagnose-Objekt. Fehlende Tabelle: {status: "missing_table", note, command, scheduled_at}. Sonst: {status, command, scheduled_at, total_snapshots, latest_taken_on, latest_taken_at, cron_latest_taken_on, days_since_last_cron, cron_days_in_last_Nd, expected_days_in_window, today_snapshots, active_entities, today_coverage}.',
                    ],
                ],
            ],
        ];
    }
}
