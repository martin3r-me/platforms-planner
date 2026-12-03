<?php

namespace Platform\Planner\Services;

use Illuminate\Support\Carbon;
use Platform\Planner\Enums\TaskLifecycleState;
use Platform\Planner\Models\PlannerTask;

/**
 * Persönliche Aufgaben-Aktionen (user-scoped) für die persönliche Sicht (home).
 *
 * Schreib-Naht als Gegenstück zum Lesekontrakt PersonTaskSummary: kapselt die
 * act-in-place-Verben, die home auf „Meine Aufgaben" anbietet (erledigen,
 * verschieben), damit Konsumenten (home) nicht am Modell oder am
 * Lifecycle-Service hängen. Jede Methode ist ownership-geprüft
 * (user_in_charge_id === $userId) und nimmt denselben kanonischen Weg wie das
 * MCP-Tool planner.tasks.PUT (LifecycleService für Übergänge).
 */
class PersonTaskActions
{
    public function __construct(private LifecycleService $lifecycle)
    {
    }

    /**
     * Aufgabe des Users auf „erledigt" setzen. Gibt false zurück, wenn sie nicht
     * gefunden wird, nicht dem User gehört oder nicht (mehr) aktiv ist.
     */
    public function complete(int $userId, int $taskId): bool
    {
        $task = $this->ownActiveTask($userId, $taskId);
        if (! $task) {
            return false;
        }

        $this->lifecycle->completeTask($task);

        return true;
    }

    /**
     * Fälligkeit einer aktiven Aufgabe des Users setzen oder leeren (null).
     * Gibt false zurück, wenn sie nicht gefunden wird / nicht dem User gehört /
     * nicht aktiv ist.
     */
    public function reschedule(int $userId, int $taskId, ?string $date): bool
    {
        $task = $this->ownActiveTask($userId, $taskId);
        if (! $task) {
            return false;
        }

        $task->update([
            'due_date' => $date ? Carbon::parse($date)->startOfDay() : null,
        ]);

        return true;
    }

    /** Aktive, dem User gehörende Aufgabe laden — sonst null. */
    private function ownActiveTask(int $userId, int $taskId): ?PlannerTask
    {
        return PlannerTask::query()
            ->where('id', $taskId)
            ->where('user_in_charge_id', $userId)
            ->where('lifecycle_state', TaskLifecycleState::ACTIVE->value)
            ->first();
    }
}
