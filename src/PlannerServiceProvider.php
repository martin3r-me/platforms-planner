<?php

namespace Platform\Planner;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Relations\Relation;
use Livewire\Livewire;
use Platform\Core\PlatformCore;
// CommandRegistry entfernt
use Platform\Core\Routing\ModuleRouter;

// Optional: Models und Policies absichern
use Platform\Planner\Models\PlannerTask;
use Platform\Planner\Models\PlannerRecurringTask;
use Platform\Planner\Models\PlannerProject;
use Platform\Planner\Policies\PlannerTaskPolicy;
use Platform\Planner\Policies\PlannerRecurringTaskPolicy;
use Platform\Planner\Policies\PlannerProjectPolicy;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Platform\Comms\Registry\ContextPresenterRegistry;
use Platform\Planner\Comms\PlannerContextPresenter;
use Illuminate\Console\Scheduling\Schedule;
use Platform\Notifications\NotificationTypeRegistry;

class PlannerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ExportService als Singleton registrieren
        $this->app->singleton(\Platform\Planner\Export\ExportService::class);

        // ActivityClock — zentrale "Wann wurde zuletzt gearbeitet"-Wahrheit
        // fuer Lifecycle-Automatik, Hygiene, Cleanup, Health.
        $this->app->singleton(\Platform\Planner\Services\ActivityClock::class);

        // LifecycleService — one place for state transitions on projects/tasks.
        $this->app->singleton(\Platform\Planner\Services\LifecycleService::class);

        // LifecycleReactivator — auto wake-up on activity signals.
        $this->app->singleton(\Platform\Planner\Services\LifecycleReactivator::class);

        // Commands registrieren
        if ($this->app->runningInConsole()) {
            $this->commands([
                \Platform\Planner\Console\Commands\MigrateSprintSlotsToProjectSlots::class,
                \Platform\Planner\Console\Commands\AiBuildManifests::class,
                \Platform\Planner\Console\Commands\MoveProjectToTeam::class,
                \Platform\Planner\Console\Commands\GenerateRecurringTasks::class,
                \Platform\Planner\Console\Commands\PostponeOverdueTasks::class,
                \Platform\Planner\Console\Commands\AssignDueDatesForUndatedTasks::class,
                \Platform\Planner\Console\Commands\AutoAssignFrogs::class,
                \Platform\Planner\Console\Commands\EncryptTaskDescriptions::class,
                \Platform\Planner\Console\Commands\ProcessAiAssignedTasks::class,
                \Platform\Planner\Console\Commands\BuildProjectSnapshotsCommand::class,
                \Platform\Planner\Console\Commands\PruneProjectSnapshotsCommand::class,
                \Platform\Planner\Console\Commands\LifecycleTickCommand::class,
            ]);

            // Scheduler-Registrierung MUSS in register() liegen (wie dev/helpdesk):
            // in boot() feuerte die afterResolving-Closure nie, weil sie zu spaet /
            // hinter fehleranfaelliger Boot-Logik registriert wurde -> Cron lief nie.
            $this->app->afterResolving(Schedule::class, function (Schedule $schedule) {
                // alle 30 Minuten AI-Tasks abarbeiten (Command schuetzt sich selbst via Cache-Lock)
                $schedule->command('planner:process-ai-tasks')
                    ->everyThirtyMinutes()
                    ->withoutOverlapping()
                    ->runInBackground()
                    ->appendOutputTo(storage_path('logs/planner-ai-tasks.log'));

                // Nightly Project-Snapshots — alle nicht-soft-deleted Projekte
                $schedule->command('planner:build-project-snapshots --trigger=cron')
                    ->dailyAt('03:00')
                    ->withoutOverlapping()
                    ->runInBackground()
                    ->appendOutputTo(storage_path('logs/planner-snapshots.log'));

                // Retention: Snapshots von > 90 Tage soft-deleteten Projekten aufraeumen
                $schedule->command('planner:prune-project-snapshots --days=90')
                    ->weeklyOn(1, '04:00')
                    ->withoutOverlapping()
                    ->runInBackground()
                    ->appendOutputTo(storage_path('logs/planner-snapshots.log'));

                // NICHT mehr geplant (Produktentscheidung 15.10.2026): Der
                // Lifecycle-Tick kippte aktive Projekte nach 45d Inaktivitaet
                // automatisch auf "ruhend" und liess sie so aus der Sicht
                // verschwinden. Es soll nichts mehr automatisch passieren —
                // Vernachlaessigung wird in der UI sichtbar gemacht und dort
                // MANUELL verworfen. Der Command 'planner:lifecycle:tick'
                // bleibt fuer manuelle/experimentelle Nutzung erhalten.
            });
        }
    }

    public function boot(): void
    {
        // Morph-Map für Extra-Fields und Entity-Links
        // 'project' statt 'planner_project' – konsistent mit ContextTypeRegistry + bestehenden DB-Einträgen
        Relation::morphMap([
            'planner_task' => \Platform\Planner\Models\PlannerTask::class,
            'project' => \Platform\Planner\Models\PlannerProject::class,
            'pc_canvas' => \Platform\Planner\Models\PlannerProjectCanvas::class,
        ]);

        // Eigener Workshop-Kanal fuer den Projekt-Canvas. Vorher teilte er sich
        // 'canvas.workshop.{id}' mit dem generischen Canvas-Modul — dessen Auth-Callback
        // in core sucht die ID in der fremden canvases-Tabelle.
        \Illuminate\Support\Facades\Broadcast::channel('planner.canvas.workshop.{canvasId}', function ($user, $canvasId) {
            $canvas = \Platform\Planner\Models\PlannerProjectCanvas::with('project')->find($canvasId);
            if (! $canvas || ! $canvas->project || ! $canvas->isVisibleTo($user)) {
                return false;
            }

            return \Illuminate\Support\Facades\Gate::forUser($user)->allows('view', $canvas->project);
        });

        // EntityLinkProvider registrieren (loose Kopplung mit Organization-Modul)
        try {
            $registry = resolve(\Platform\Organization\Services\EntityLinkRegistry::class);
            $registry->register(new \Platform\Planner\Organization\PlannerEntityLinkProvider());
            // Kundenansicht für geteilte Knoten (Kunden-Tor) — nur, wenn organization sie schon kennt
            if (method_exists($registry, 'registerShareView')) {
                $registry->registerShareView(new \Platform\Planner\Organization\PlannerShareView());
            }
        } catch (\Throwable $e) {
            // Organization-Modul nicht geladen
        }

        // Arbeitsfeld der Agenten (GET/POST /api/org/agent/field) — nur, wenn organization es schon kennt
        if (class_exists(\Platform\Organization\Support\AgentFieldSources::class)) {
            \Platform\Organization\Support\AgentFieldSources::register(new \Platform\Planner\Organization\PlannerAgentField());
        }

        // Lifecycle auto-reactivation: dormant projects wake up on any
        // activity signal. Reactivator itself guards against self-loops
        // and no-ops when the project is not dormant.
        \Platform\Planner\Models\PlannerProject::updated(function ($project) {
            resolve(\Platform\Planner\Services\LifecycleReactivator::class)
                ->onProjectUpdated($project);
        });
        \Platform\Planner\Models\PlannerTask::saved(function ($task) {
            resolve(\Platform\Planner\Services\LifecycleReactivator::class)
                ->onTaskSaved($task);
        });
        \Platform\Planner\Models\PlannerProjectCanvasBlock::saved(function ($block) {
            resolve(\Platform\Planner\Services\LifecycleReactivator::class)
                ->onCanvasBlockSaved($block);
        });
        if (class_exists(\Platform\Organization\Models\OrganizationTimeEntry::class)) {
            \Platform\Organization\Models\OrganizationTimeEntry::created(function ($entry) {
                resolve(\Platform\Planner\Services\LifecycleReactivator::class)
                    ->onTimeEntryCreated($entry);
            });
        }

        // KeyResultMetricProvider registrieren (KR-Metriken aus dem Planner)
        try {
            resolve(\Platform\Core\Services\KeyResultMetricRegistry::class)
                ->register(new \Platform\Planner\Organization\PlannerKeyResultMetricProvider());
        } catch (\Throwable $e) {
            // Registry nicht verfügbar
        }

        // ImpactSource registrieren (Wirkung im people-Modul, loose Kopplung).
        // PlannerImpactSource erbt von einer people-Klasse → nur instanziieren, wenn people da ist.
        try {
            if (class_exists(\Platform\People\Support\ImpactSourceBase::class)) {
                resolve(\Platform\People\Services\ImpactSourceRegistry::class)
                    ->register(new \Platform\Planner\People\PlannerImpactSource());
            }
        } catch (\Throwable $e) {
            // people-Modul nicht geladen
        }

        // PersonActivityProvider registrieren (loose Kopplung mit Organization-Modul)
        try {
            resolve(\Platform\Organization\Services\PersonActivityRegistry::class)
                ->register(new \Platform\Planner\Organization\PlannerPersonActivityProvider());
        } catch (\Throwable $e) {
            // Organization-Modul nicht geladen
        }

        // Verbalization-Template registrieren (loose Kopplung mit Core-Verbalizer)
        try {
            resolve(\Platform\Core\Verbalization\Template\TemplateRegistry::class)
                ->register(new \Platform\Planner\Verbalization\PlannerProjectTemplate());
        } catch (\Throwable $e) {
            // Verbalizer-Stack nicht vorhanden
        }

        // Subject-Collector registrieren (fuer Feed-Pipeline)
        try {
            resolve(\Platform\Core\Verbalization\SubjectCollector\SubjectCollectorRegistry::class)
                ->register(new \Platform\Planner\Verbalization\PlannerProjectSubjectCollector());
        } catch (\Throwable $e) {
            // Collector-Registry nicht vorhanden
        }

        // Modul-Registrierung nur, wenn Config & Tabelle vorhanden
        if (
            config()->has('planner.routing') &&
            config()->has('planner.navigation') &&
            PlatformCore::modulesTableExists()
        ) {
            PlatformCore::registerModule([
                'key'        => 'planner',
                'title'      => 'Projekte',
                'group'      => 'planning',
                'routing'    => config('planner.routing'),
                'guard'      => config('planner.guard'),
                'navigation' => config('planner.navigation'),
                'sidebar'    => config('planner.sidebar'),
                'billables'  => config('planner.billables'),
            ]);
        }

        // Routen nur laden, wenn das Modul registriert wurde
        if (PlatformCore::getModule('planner')) {
            ModuleRouter::group('planner', function () {
                $this->loadRoutesFrom(__DIR__.'/../routes/guest.php');
            }, requireAuth: false);

            ModuleRouter::group('planner', function () {
                $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
            });

            // API-Routen registrieren
            ModuleRouter::apiGroup('planner', function () {
                $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
            });

            // Embedded Routes OHNE Modul-Routing (keine Auth-Middleware)
            Route::domain(parse_url(config('app.url'), PHP_URL_HOST))
                ->middleware(['web', 'teams.sdk.auth']) // Teams SDK Auth hinzufügen
                ->prefix('planner')
                ->group(__DIR__.'/../routes/embedded.php');
        }

        // Comms: Kontext-Resolver registrieren (Inbox / Badges)
        if (class_exists(ContextPresenterRegistry::class) && class_exists(PlannerContextPresenter::class)) {
            ContextPresenterRegistry::add(PlannerContextPresenter::class);
        }

        // Config veröffentlichen & zusammenführen
        $this->publishes([
            __DIR__.'/../config/planner.php' => config_path('planner.php'),
        ], 'config');

        $this->mergeConfigFrom(__DIR__.'/../config/planner.php', 'planner');

        // Migrations, Views, Livewire-Komponenten
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'planner');
        // <x-planner::actionbar>, <x-planner::menu-item> — einheitliche Planner-Actionbar
        \Illuminate\Support\Facades\Blade::anonymousComponentPath(__DIR__ . '/../resources/views/components', 'planner');
        $this->registerLivewireComponents();

        // CalDAV: Aufgaben als VTODO an der Core-DAV-Infrastruktur (VTODO ->
        // Apple Erinnerungen). Nur der Planner-spezifische Teil; Server/Auth/
        // Routing liegen im Core. Siehe docs/caldav.md.
        app(\Platform\Core\Dav\DavModuleRegistry::class)
            ->register(new \Platform\Planner\Dav\PlannerCalDavModule());
        
        // Embedded Komponenten manuell registrieren
        Livewire::component('planner.embedded.project', \Platform\Planner\Livewire\Embedded\Project::class);
        Livewire::component('planner.embedded.task', \Platform\Planner\Livewire\Embedded\Task::class);

        // Policies mit standardisierter Registrierung
        $this->registerPolicies();

        // Observer registrieren
        $this->registerObservers();

        // Notification-Typen registrieren
        $this->registerNotificationTypes();

        // Custom Route Model Binding für PlannerTask - leitet bei fehlenden Tasks weiter
        $this->registerCustomRouteBindings();

        // Modelle-Scan & Schema-Registry-Meta entfernt (war für Agent)

        // Commands entfernt - Sidebar soll leer sein

        // RouteToolExporter entfernt - Sidebar soll leer sein
        
        // Tools registrieren (loose gekoppelt - für AI/Chat)
        $this->registerTools();

        // Error Reporter Registration
        try {
            resolve(\Platform\Core\Services\ErrorReporterRegistry::class)
                ->register('planner', 'Platform\\Planner');
        } catch (\Throwable $e) {}

        // Scheduler-Registrierung erfolgt in register() (siehe dort) — nicht hier in boot(),
        // damit die afterResolving-Closure garantiert vor der Schedule-Aufloesung greift.
    }
    
    /**
     * Registriert Planner-Tools für die AI/Chat-Funktionalität
     * 
     * HINWEIS: Tools werden auch automatisch via Auto-Discovery gefunden,
     * aber manuelle Registrierung stellt sicher, dass sie verfügbar sind.
     */
    protected function registerTools(): void
    {
        try {
            $registry = resolve(\Platform\Core\Tools\ToolRegistry::class);
            
            // Overview-Tool
            $registry->register(new \Platform\Planner\Tools\PlannerOverviewTool());
            
            // Projekt-Tools
            $registry->register(new \Platform\Planner\Tools\CreateProjectTool());
            $registry->register(new \Platform\Planner\Tools\ListProjectsTool());
            $registry->register(new \Platform\Planner\Tools\GetProjectTool());
            $registry->register(new \Platform\Planner\Tools\ListProjectsHealthTool());
            $registry->register(new \Platform\Planner\Tools\UpdateProjectTool());
            $registry->register(new \Platform\Planner\Tools\ProjectVerbalizeTool());
            $registry->register(new \Platform\Planner\Tools\DeleteProjectTool());
            $registry->register(new \Platform\Planner\Tools\RestoreProjectTool());
            $registry->register(new \Platform\Planner\Tools\TransferProjectTool());

            // Slot-Tools
            $registry->register(new \Platform\Planner\Tools\CreateProjectSlotTool());
            $registry->register(new \Platform\Planner\Tools\ListProjectSlotsTool());
            $registry->register(new \Platform\Planner\Tools\GetProjectSlotTool());
            $registry->register(new \Platform\Planner\Tools\UpdateProjectSlotTool());
            $registry->register(new \Platform\Planner\Tools\DeleteProjectSlotTool());
            $registry->register(new \Platform\Planner\Tools\MoveProjectSlotTool());
            
            // Task-Tools
            $registry->register(new \Platform\Planner\Tools\CreateTaskTool());
            $registry->register(new \Platform\Planner\Tools\ListTasksTool());
            $registry->register(new \Platform\Planner\Tools\ListTaskGroupsTool());
            $registry->register(new \Platform\Planner\Tools\CreateTaskGroupTool());
            $registry->register(new \Platform\Planner\Tools\UpdateTaskTool());
            $registry->register(new \Platform\Planner\Tools\BulkCreateTasksTool());
            $registry->register(new \Platform\Planner\Tools\BulkUpdateTasksTool());
            $registry->register(new \Platform\Planner\Tools\DeleteTaskTool());
            $registry->register(new \Platform\Planner\Tools\TransferTaskTool());
            $registry->register(new \Platform\Planner\Tools\CreateRecurringTaskTool());
            $registry->register(new \Platform\Planner\Tools\ListRecurringTasksTool());
            $registry->register(new \Platform\Planner\Tools\UpdateRecurringTaskTool());
            $registry->register(new \Platform\Planner\Tools\DeleteRecurringTaskTool());

            // Canvas-Tools
            $registry->register(new \Platform\Planner\Tools\Canvas\CanvasOverviewTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\GetCanvasTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\UpdateCanvasTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\ListEntriesTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\CreateEntryTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\UpdateEntryTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\DeleteEntryTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\BulkCreateEntriesTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\ReorderEntriesTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\CreateSnapshotTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\ListSnapshotsTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\GetSnapshotTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\CanvasChangesTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\RestoreCanvasVersionTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\CompleteKickoffTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\ExportCanvasTool());
            $registry->register(new \Platform\Planner\Tools\Canvas\CanvasStatusTool());

            // Project-Snapshots (Tages-Health-Snapshot pro Projekt)
            $registry->register(new \Platform\Planner\Tools\GetProjectSnapshotTool());
            $registry->register(new \Platform\Planner\Tools\CreateProjectSnapshotTool());
            $registry->register(new \Platform\Planner\Tools\GetProjectSnapshotTrendTool());

            // Einstieg: Projekt auf allen drei Achsen (Canvas · Logbuch · Aufgaben)
            $registry->register(new \Platform\Planner\Tools\ProjectBriefTool());

            // Projekt-Logbuch (append-only Verlauf: Entscheidung/Meilenstein/Risiko)
            $registry->register(new \Platform\Planner\Tools\Logbook\ListLogbookEntriesTool());
            $registry->register(new \Platform\Planner\Tools\Logbook\AppendLogbookEntryTool());
            $registry->register(new \Platform\Planner\Tools\Logbook\DraftLogbookEntryTool());

            // Cross-System-Diagnose: laufen die naechtlichen Snapshot-Crons? (planner/helpdesk/dev)
            $registry->register(new \Platform\Planner\Tools\SnapshotSystemsDiagnoseTool());
        } catch (\Throwable $e) {
            // Silent fail - ToolRegistry möglicherweise nicht verfügbar
            \Log::warning('Planner: Tool-Registrierung fehlgeschlagen', ['error' => $e->getMessage()]);
        }
    }

    protected function registerNotificationTypes(): void
    {
        NotificationTypeRegistry::register('planner.task.assigned', [
            'label'            => 'Aufgabe zugewiesen',
            'description'      => 'Wenn dir eine Aufgabe zugewiesen wird',
            'group'            => 'planner',
            'default_channels' => ['database', 'pushover'],
        ]);

        NotificationTypeRegistry::register('planner.task.due_soon', [
            'label'            => 'Deadline naht',
            'description'      => 'Wenn eine Aufgabe bald fällig ist',
            'group'            => 'planner',
            'default_channels' => ['database'],
        ]);

        NotificationTypeRegistry::register('planner.task.completed', [
            'label'            => 'Aufgabe erledigt',
            'description'      => 'Wenn eine zugewiesene Aufgabe als erledigt markiert wird',
            'group'            => 'planner',
            'default_channels' => ['database'],
        ]);
    }

    protected function registerLivewireComponents(): void
    {
        $basePath = __DIR__ . '/Livewire';
        $baseNamespace = 'Platform\\Planner\\Livewire';
        $prefix = 'planner';

        if (!is_dir($basePath)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($basePath)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relativePath = str_replace($basePath . DIRECTORY_SEPARATOR, '', $file->getPathname());
            $classPath = str_replace(['/', '.php'], ['\\', ''], $relativePath);
            $class = $baseNamespace . '\\' . $classPath;

            if (!class_exists($class)) {
                continue;
            }

            // crm.contact.index aus crm + contact/index.php
            $aliasPath = str_replace(['\\', '/'], '.', Str::kebab(str_replace('.php', '', $relativePath)));
            $alias = $prefix . '.' . $aliasPath;

            Livewire::component($alias, $class);
        }
    }

    protected function registerPlannerModels(): void
    {
        $baseNs = 'Platform\\Planner\\Models\\';
        $baseDir = __DIR__ . '/Models';
        if (!is_dir($baseDir)) {
            return;
        }
        foreach (scandir($baseDir) as $file) {
            if (!str_ends_with($file, '.php')) continue;
            $class = $baseNs . pathinfo($file, PATHINFO_FILENAME);
            if (!class_exists($class)) continue;
            try {
                $model = new $class();
                if (!method_exists($model, 'getTable')) continue;
                $table = $model->getTable();
                if (!\Illuminate\Support\Facades\Schema::hasTable($table)) continue;
                $moduleKey = \Illuminate\Support\Str::before($table, '_');
                $entityKey = \Illuminate\Support\Str::after($table, '_');
                if ($moduleKey !== 'planner' || $entityKey === '') continue;
                $modelKey = $moduleKey.'.'.$entityKey;
                $this->registerModel($modelKey, $class);
            } catch (\Throwable $e) {
                \Log::info('PlannerServiceProvider: Scan-Registrierung übersprungen für '.$class.': '.$e->getMessage());
                continue;
            }
        }
    }

    protected function registerModel(string $modelKey, string $eloquentClass): void
    {
        if (!class_exists($eloquentClass)) {
            \Log::info("PlannerServiceProvider: Klasse {$eloquentClass} existiert nicht");
            return;
        }

        $model = new $eloquentClass();
        $table = $model->getTable();
        if (!\Illuminate\Support\Facades\Schema::hasTable($table)) {
            \Log::info("PlannerServiceProvider: Tabelle {$table} existiert nicht");
            return;
        }

        // Basis-Daten
        $columns = \Illuminate\Support\Facades\Schema::getColumnListing($table);
        $fields = array_values($columns);
        
        // Debug-Logs entfernt
        
        // Standard-Logik für alle Modelle
        $selectable = array_values(array_slice($fields, 0, 6));
        $labelKey = in_array('name', $fields, true) ? 'name' : (in_array('title', $fields, true) ? 'title' : 'id');
        
        $writable = $model->getFillable();
        
        $sortable = array_values(array_intersect($fields, ['id','name','title','created_at','updated_at']));
        $filterable = array_values(array_intersect($fields, ['id','uuid','name','title','team_id','user_id','lifecycle_state']));

        // Required-Felder per Doctrine DBAL
        $required = [];
        try {
            $connection = \DB::connection();
            $schemaManager = method_exists($connection, 'getDoctrineSchemaManager')
                ? $connection->getDoctrineSchemaManager()
                : ($connection->getDoctrineSchemaManager ?? null);
            if ($schemaManager) {
                $doctrineTable = $schemaManager->listTableDetails($table);
                foreach ($doctrineTable->getColumns() as $col) {
                    $name = $col->getName();
                    if ($name === 'id' || $col->getAutoincrement()) continue;
                    $notNull = !$col->getNotnull(); // Doctrine returns true for nullable
                    $hasDefault = $col->getDefault() !== null;
                    if ($notNull && !$hasDefault) {
                        $required[] = $name;
                    }
                }
                $required = array_values(array_intersect($required, $fields));
            }
        } catch (\Throwable $e) {
            $required = [];
        }

        // Relations (belongsTo) per Reflection
        $relations = [];
        $foreignKeys = [];
        try {
            $ref = new \ReflectionClass($eloquentClass);
            foreach ($ref->getMethods() as $method) {
                if (!$method->isPublic() || $method->isStatic()) continue;
                if ($method->getNumberOfParameters() > 0) continue;
                if ($method->getDeclaringClass()->getName() !== $eloquentClass) continue;
                $name = $method->getName();

                // DocComment für belongsTo-Relationen parsen
                $docComment = $method->getDocComment();
                if ($docComment && preg_match('/@return \s*\\\\Illuminate\\\\Database\\\\Eloquent\\\\Relations\\\\BelongsTo<([^>]+)>/', $docComment, $matches)) {
                    $targetClass = $matches[1];
                    if (class_exists($targetClass)) {
                        $targetModel = new $targetClass();
                        $targetTable = $targetModel->getTable();
                        $targetModuleKey = \Illuminate\Support\Str::before($targetTable, '_');
                        $targetEntityKey = \Illuminate\Support\Str::after($targetTable, '_');
                        $targetModelKey = $targetModuleKey . '.' . $targetEntityKey;

                        // Versuche, foreign_key und owner_key zu erraten
                        $fk = \Illuminate\Support\Str::snake($name) . '_id';
                        $ownerKey = 'id';

                        // Überprüfung, ob die Spalte im aktuellen Modell existiert
                        if (in_array($fk, $fields, true)) {
                            $relations[$name] = [
                                'type' => 'belongsTo',
                                'target' => $targetModelKey,
                                'foreign_key' => $fk,
                                'owner_key' => $ownerKey,
                                'fields' => ['id', \Platform\Core\Schema\ModelSchemaRegistry::meta($targetModelKey, 'label_key') ?: 'name'],
                            ];
                            $foreignKeys[$fk] = [
                                'references' => $targetModelKey,
                                'field' => $ownerKey,
                                'label_key' => \Platform\Core\Schema\ModelSchemaRegistry::meta($targetModelKey, 'label_key') ?: 'name',
                            ];
                        }
                    }
                }
                // HasMany erkennen
                if ($docComment && preg_match('/@return \s*\\\\Illuminate\\\\Database\\\\Eloquent\\\\Relations\\\\HasMany<([^>]+)>/', $docComment, $m2)) {
                    $tClass = $m2[1];
                    if (class_exists($tClass)) {
                        $tModel = new $tClass();
                        $tTable = $tModel->getTable();
                        $tMod = \Illuminate\Support\Str::before($tTable, '_');
                        $tEnt = \Illuminate\Support\Str::after($tTable, '_');
                        $tKey = $tMod.'.'.$tEnt;
                        $relations[$name] = [ 'type' => 'hasMany', 'target' => $tKey ];
                    }
                }
                // BelongsToMany erkennen
                if ($docComment && preg_match('/@return \s*\\\\Illuminate\\\\Database\\\\Eloquent\\\\Relations\\\\BelongsToMany<([^>]+)>/', $docComment, $m3)) {
                    $tClass = $m3[1];
                    if (class_exists($tClass)) {
                        $tModel = new $tClass();
                        $tTable = $tModel->getTable();
                        $tMod = \Illuminate\Support\Str::before($tTable, '_');
                        $tEnt = \Illuminate\Support\Str::after($tTable, '_');
                        $tKey = $tMod.'.'.$tEnt;
                        $relations[$name] = [ 'type' => 'belongsToMany', 'target' => $tKey ];
                    }
                }
            }
        } catch (\Throwable $e) {
            \Log::info("PlannerServiceProvider: Fehler beim Ermitteln der Relationen für {$eloquentClass}: " . $e->getMessage());
        }

        // Enums und sprachmodell-relevante Daten
        $enums = [];
        $descriptions = [];
        try {
            $ref = new \ReflectionClass($eloquentClass);
            foreach ($ref->getProperties() as $property) {
                $docComment = $property->getDocComment();
                if ($docComment) {
                    // Enum-Definitionen finden
                    if (preg_match('/@var\s+([A-Za-z0-9\\\\]+)/', $docComment, $matches)) {
                        $type = $matches[1];
                        if (str_contains($type, 'Enum') || str_contains($type, 'Status')) {
                            $enums[$property->getName()] = $type;
                        }
                    }
                    // Beschreibungen finden
                    if (preg_match('/@description\s+(.+)/', $docComment, $matches)) {
                        $descriptions[$property->getName()] = $matches[1];
                    }
                }
            }
        } catch (\Throwable $e) {
            // ignore
        }

        \Platform\Core\Schema\ModelSchemaRegistry::register($modelKey, [
            'fields' => $fields,
            'filterable' => $filterable,
            'sortable' => $sortable,
            'selectable' => $selectable,
            'relations' => $relations,
            'required' => $required,
            'writable' => $writable,
            'foreign_keys' => $foreignKeys,
            'enums' => $enums,
            'descriptions' => $descriptions,
            'meta' => [
                'eloquent' => $eloquentClass,
                'show_route' => null,
                'route_param' => null,
                'label_key' => $labelKey,
            ],
        ]);

        // Debug-Logs entfernt
    }

    /**
     * Registriert Policies für das Planner-Modul
     */
    protected function registerPolicies(): void
    {
        // Standardisierte Policy-Registrierung
        $policies = [
            PlannerTask::class => PlannerTaskPolicy::class,
            PlannerProject::class => PlannerProjectPolicy::class,
            PlannerRecurringTask::class => PlannerRecurringTaskPolicy::class,
        ];

        foreach ($policies as $model => $policy) {
            if (class_exists($model) && class_exists($policy)) {
                Gate::policy($model, $policy);
            }
        }
    }

    /**
     * Registriert Observer für Models
     */
    protected function registerObservers(): void
    {
        PlannerTask::observe(\Platform\Planner\Observers\PlannerTaskObserver::class);
    }

    /**
     * Registriert Custom Route Model Bindings
     * Verhindert 404-Fehler bei gelöschten Tasks durch Weiterleitung
     */
    protected function registerCustomRouteBindings(): void
    {
        Route::bind('plannerTask', function ($value) {
            $task = PlannerTask::find($value);
            
            // Wenn Task nicht existiert (z.B. wurde gelöscht), weiterleiten statt 404
            if (!$task) {
                // Versuche, zur MyTasks-Seite zu redirecten
                // Da wir hier in einem Route-Binding sind, können wir nicht direkt redirecten
                // Stattdessen werfen wir eine spezielle Exception, die in der mount() behandelt wird
                // Oder wir geben null zurück und lassen mount() damit umgehen
                return null;
            }
            
            return $task;
        });
    }
}