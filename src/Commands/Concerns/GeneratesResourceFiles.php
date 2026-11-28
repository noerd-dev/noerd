<?php

declare(strict_types=1);

namespace Noerd\Commands\Concerns;

use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

use function Laravel\Prompts\select;

use Noerd\Models\TenantApp;
use Noerd\Services\RelationFieldRegistry;
use Noerd\Support\ListColumnIntrospection;
use Noerd\Support\ModulesPath;
use Symfony\Component\Yaml\Yaml;

trait GeneratesResourceFiles
{
    protected const EXCLUDED_COLUMNS = [
        'id',
        'tenant_id',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    /**
     * DB column types the list map (ListColumnIntrospection::COLUMN_TYPE_MAP)
     * shows as text but the detail form edits differently. Every other type is
     * derived from the list map through LIST_TO_DETAIL_TYPE, so a DB type the
     * list knows as a number is a number field as well.
     */
    protected const TYPE_MAP_DETAIL = [
        'text' => 'textarea',
        'longtext' => 'textarea',
        'mediumtext' => 'textarea',
        'json' => 'textarea',
    ];

    /**
     * DB column types the generated detail form leaves out (generateDetailYaml()):
     * a JSON document is no form field (custom_attributes, settings arrays) — a
     * hand-written field edits it.
     */
    protected const DETAIL_SKIPPED_TYPES = ['json', 'jsonb'];

    /** List column type → detail field type. */
    protected const LIST_TO_DETAIL_TYPE = [
        'bool' => 'checkbox',
        'number' => 'number',
        'date' => 'date',
        'datetime' => 'datetime-local',
        'time' => 'time',
    ];

    protected const MAX_LIST_COLUMNS = 8;

    protected string $modelClass;

    protected string $modelBaseName;

    protected string $entity;

    protected string $entities;

    protected ?string $appName = null;

    protected string $appConfigName;

    protected string $tableName;

    protected array $columns = [];

    protected string $stubPath;

    /** Name of the detail route once addDetailRoute() confirmed it exists. */
    protected ?string $detailRouteName = null;

    /**
     * The module directory when the selected app is a module ({modules}/{app}
     * with a composer.json); null when the app lives in the project root.
     */
    protected ?string $moduleDir = null;

    /** Livewire namespace prefix of the generated components (`{app}::` for a module). */
    protected string $componentPrefix = '';

    protected function getStubPath(): string
    {
        return __DIR__ . '/../stubs/resource';
    }

    protected function resolveModelClass(string $name): ?string
    {
        $appModelsClass = 'App\\Models\\' . $name;
        $candidates = [];

        if (class_exists($appModelsClass)) {
            $candidates[] = $appModelsClass;
        }

        if (config('noerd.generators.search_modules', true)) {
            $modulesPath = ModulesPath::absolute();

            if ($this->filesystem->isDirectory($modulesPath)) {
                foreach ($this->filesystem->directories($modulesPath) as $moduleDir) {
                    $composerPath = "{$moduleDir}/composer.json";
                    if (! $this->filesystem->exists($composerPath)) {
                        continue;
                    }

                    $composer = json_decode($this->filesystem->get($composerPath), true);
                    $autoload = $composer['autoload']['psr-4'] ?? [];

                    foreach (array_keys($autoload) as $ns) {
                        $candidate = $ns . 'Models\\' . $name;
                        if (class_exists($candidate) && ! in_array($candidate, $candidates)) {
                            $candidates[] = $candidate;
                        }
                    }
                }
            }
        }

        if (count($candidates) === 0) {
            return null;
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        return select(
            label: "Multiple models found for \"{$name}\". Which one should be used?",
            options: $candidates,
        );
    }

    protected function initializeFromModel(string $modelClass): int
    {
        $this->modelClass = $modelClass;

        if (! str_contains($this->modelClass, '\\')) {
            $resolved = $this->resolveModelClass($this->modelClass);

            if ($resolved === null) {
                $this->error("No model class found for \"{$this->modelClass}\" in App\\Models or module namespaces.");

                return self::FAILURE;
            }

            $this->modelClass = $resolved;
        }

        if (! class_exists($this->modelClass)) {
            $this->error("Class {$this->modelClass} does not exist.");

            return self::FAILURE;
        }

        $instance = new $this->modelClass();

        if (! $instance instanceof Model) {
            $this->error("{$this->modelClass} is not an Eloquent Model.");

            return self::FAILURE;
        }

        $this->modelBaseName = class_basename($this->modelClass);
        $this->entity = Str::kebab($this->modelBaseName);
        $this->entities = Str::plural($this->entity);
        $this->tableName = $instance->getTable();

        $this->appName = $this->detectModuleName();

        return self::SUCCESS;
    }

    protected function initializeFromEntity(string $entity): void
    {
        $this->entity = Str::kebab($entity);
        $this->entities = Str::plural($this->entity);
        $this->modelBaseName = Str::studly($entity);

        $resolved = $this->resolveModelClass($this->modelBaseName);
        if ($resolved !== null) {
            $this->modelClass = $resolved;
        }
    }

    protected function selectApp(?string $preselectedApp = null): int
    {
        if ($preselectedApp) {
            $this->appConfigName = Str::lower($preselectedApp);
            if (! $this->appName) {
                $this->appName = $this->appConfigName;
            }

            $this->resolveModuleTarget();

            return self::SUCCESS;
        }

        $apps = TenantApp::where('is_active', true)->pluck('title', 'name')->toArray();

        if (empty($apps)) {
            $this->error('No active apps found in tenant_apps.');

            return self::FAILURE;
        }

        $selectedName = select(label: 'Which app should this resource belong to?', options: $apps);
        $this->appConfigName = Str::lower((string) $selectedName);

        if (! $this->appName) {
            $this->appName = $this->appConfigName;
        }

        $this->resolveModuleTarget();

        return self::SUCCESS;
    }

    /**
     * An app scaffolded as a module (noerd:make-app → Module / noerd:make-module) owns
     * its files: Blade components go into the module (Livewire namespace `{app}::`),
     * routes into `routes/{app}-routes.php`, YAML and navigation into the module
     * copy AND the installed project copy. Everything else targets the project root.
     */
    protected function resolveModuleTarget(): void
    {
        $moduleDir = ModulesPath::absolute($this->appConfigName);

        if (! $this->filesystem->exists("{$moduleDir}/composer.json")) {
            $this->moduleDir = null;
            $this->componentPrefix = '';

            return;
        }

        $this->moduleDir = $moduleDir;
        $this->componentPrefix = "{$this->appConfigName}::";
        $this->line('<comment>Target:</comment> module ' . ModulesPath::relative() . "/{$this->appConfigName}");
    }

    protected function bladeBasePath(): string
    {
        return $this->moduleDir
            ? "{$this->moduleDir}/resources/views/components"
            : base_path('resources/views/components');
    }

    protected function routeFilePath(): string
    {
        return $this->moduleDir
            ? "{$this->moduleDir}/routes/{$this->appConfigName}-routes.php"
            : base_path('routes/web.php');
    }

    /** The route file as shown in prompts and messages. */
    protected function routeFileDisplay(): string
    {
        return $this->moduleDir
            ? ModulesPath::relative() . "/{$this->appConfigName}/routes/{$this->appConfigName}-routes.php"
            : 'routes/web.php';
    }

    /**
     * Every app-config directory a YAML file is written to — the module copy first
     * (the template the install command publishes), then the installed project copy.
     *
     * @return array<int, string>
     */
    protected function yamlBasePaths(): array
    {
        $paths = [];

        if ($this->moduleDir) {
            $paths[] = "{$this->moduleDir}/app-configs/{$this->appConfigName}";
        }

        $paths[] = base_path("app-configs/{$this->appConfigName}");

        return $paths;
    }

    /**
     * Write a YAML file into every app-config copy. Returns the first written path,
     * or '' when the file already exists in every copy.
     */
    protected function writeYaml(string $relative, string $content): string
    {
        $written = '';

        foreach ($this->yamlBasePaths() as $base) {
            $path = "{$base}/{$relative}";

            if ($this->checkFileExists($path)) {
                continue;
            }

            $this->filesystem->ensureDirectoryExists(dirname($path));
            $this->filesystem->put($path, $content);
            $this->line("<info>Created:</info> {$path}");

            $written = $written === '' ? $path : $written;
        }

        return $written;
    }

    /** The route content read from the route file (an empty string when it does not exist yet). */
    protected function routeFileContent(): string
    {
        $routeFile = $this->routeFilePath();

        return $this->filesystem->exists($routeFile) ? $this->filesystem->get($routeFile) : '';
    }

    protected function readColumns(): int
    {
        try {
            $allColumns = Schema::getColumns($this->tableName);
        } catch (Exception $e) {
            $this->error("Could not read columns for table '{$this->tableName}': " . $e->getMessage());

            return self::FAILURE;
        }

        $this->columns = array_filter(
            $allColumns,
            fn(array $col) => ! in_array($col['name'], self::EXCLUDED_COLUMNS),
        );

        if (empty($this->columns)) {
            $this->error('No columns found after filtering.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    protected function detectModuleName(): ?string
    {
        $modulesPath = ModulesPath::absolute();
        $moduleDirs = $this->filesystem->isDirectory($modulesPath) ? $this->filesystem->directories($modulesPath) : [];

        foreach ($moduleDirs as $moduleDir) {
            $composerPath = "{$moduleDir}/composer.json";
            if (! $this->filesystem->exists($composerPath)) {
                continue;
            }

            $composer = json_decode($this->filesystem->get($composerPath), true);
            $autoload = $composer['autoload']['psr-4'] ?? [];

            foreach ($autoload as $ns => $path) {
                if (isset($this->modelClass) && str_starts_with($this->modelClass, $ns)) {
                    return basename($moduleDir);
                }
            }
        }

        return null;
    }

    protected function processStub(string $stubName): string
    {
        $path = $this->getStubPath() . "/{$stubName}";

        if (! $this->filesystem->exists($path)) {
            throw new Exception("Stub not found: {$stubName}");
        }

        $content = $this->filesystem->get($path);

        return str_replace(
            [
                '{{ModelClass}}',
                '{{ModelBaseName}}',
                '{{ModelTitle}}',
                '{{entity}}',
                '{{entities}}',
                '{{ns}}',
            ],
            [
                $this->modelClass ?? '',
                $this->modelBaseName,
                Str::headline($this->entity),
                $this->entity,
                $this->entities,
                $this->componentPrefix,
            ],
            $content,
        );
    }

    protected function generateListYaml(): string
    {
        $lines = [];
        $entitiesHeadline = Str::headline($this->entities);
        $entityHeadline = Str::headline($this->entity);
        $lines[] = "title: {$entitiesHeadline}";
        $lines[] = 'defaultSort:';
        $lines[] = '  field: id';
        $lines[] = '  direction: desc';
        $lines[] = 'actions:';
        $lines[] = "  - label: New {$entityHeadline}";
        if ($this->detailRouteName !== null) {
            $lines[] = "    modalRoute: {$this->detailRouteName}";
            $lines[] = "    modalComponent: {$this->componentPrefix}{$this->entity}-detail";
        } else {
            $lines[] = '    action: listAction';
        }
        $lines[] = 'columns:';

        $listColumns = array_filter(
            $this->columns,
            fn(array $col) => $this->getListType($col['type'] ?? $col['type_name']) !== null,
        );

        $listColumns = array_slice(array_values($listColumns), 0, self::MAX_LIST_COLUMNS);

        foreach ($listColumns as $col) {
            $field = $col['name'];
            $type = $this->getListType($col['type'] ?? $col['type_name']);
            $label = Str::headline($field);
            $width = $this->guessColumnWidth($type);

            $lines[] = "  - field: {$field}";
            $lines[] = "    label: {$label}";
            $lines[] = "    width: {$width}";

            if ($type !== 'text') {
                $lines[] = "    type: {$type}";
            }
        }

        return implode("\n", $lines) . "\n";
    }

    protected function generateDetailYaml(): string
    {
        $lines = [];
        $entityHeadline = Str::headline($this->entity);
        $lines[] = "title: {$entityHeadline}";
        $lines[] = 'fields:';

        foreach ($this->columns as $col) {
            $field = $col['name'];

            if ($this->isJsonColumn($col)) {
                continue;
            }

            // A foreign key becomes the relation field registered for it (customer_id → customerRelation).
            $relationType = app(RelationFieldRegistry::class)->typeForColumn($field);
            $type = $relationType ?? $this->getDetailType($col['type'] ?? $col['type_name']);
            $label = Str::headline($relationType !== null ? Str::beforeLast($field, '_id') : $field);

            $lines[] = "  - name: detailData.{$field}";
            $lines[] = "    label: {$label}";
            $lines[] = "    type: {$type}";
            $lines[] = '    colspan: 6';

            // Required only where the database has no answer of its own: NOT NULL without a default.
            if (! $col['nullable'] && ($col['default'] ?? null) === null && ! ($col['auto_increment'] ?? false)) {
                $lines[] = '    required: true';
            }
        }

        return implode("\n", $lines) . "\n";
    }

    protected function createListBlade(): string
    {
        $path = "{$this->bladeBasePath()}/{$this->entities}-list.blade.php";

        if ($this->checkFileExists($path)) {
            return '';
        }

        $this->filesystem->ensureDirectoryExists(dirname($path));
        $this->filesystem->put($path, $this->processStub('list.blade.stub'));
        $this->line("<info>Created:</info> {$path}");

        return $path;
    }

    protected function createDetailBlade(): string
    {
        $path = "{$this->bladeBasePath()}/{$this->entity}-detail.blade.php";

        if ($this->checkFileExists($path)) {
            return '';
        }

        $this->filesystem->ensureDirectoryExists(dirname($path));
        $this->filesystem->put($path, $this->processStub('detail.blade.stub'));
        $this->line("<info>Created:</info> {$path}");

        return $path;
    }

    protected function createPageBlade(): string
    {
        $path = "{$this->bladeBasePath()}/{$this->entity}-page.blade.php";

        if ($this->checkFileExists($path)) {
            return '';
        }

        $stub = isset($this->modelClass) ? 'page.blade.stub' : 'page-plain.blade.stub';

        $this->filesystem->ensureDirectoryExists(dirname($path));
        $this->filesystem->put($path, $this->processStub($stub));
        $this->line("<info>Created:</info> {$path}");

        return $path;
    }

    /**
     * A model-backed page embeds its detail through the page YAML (`detail:`).
     */
    protected function createPageYaml(): string
    {
        if (! isset($this->modelClass)) {
            return '';
        }

        return $this->writeYaml(
            "pages/{$this->entity}-page.yml",
            'title: ' . Str::headline($this->entity) . "\ndetail: {$this->componentPrefix}{$this->entity}-detail\n",
        );
    }

    /**
     * Generated routes always sit behind the noerd auth/tenant middleware and
     * the app gate — exactly like the routes of a shipped module.
     */
    protected function appendRoute(string $route): void
    {
        $routeFile = $this->routeFilePath();
        $group = "Route::middleware(['noerd', 'app-access:{$this->appConfigName}'])->group(function (): void {\n    {$route}\n});";

        if (! $this->filesystem->exists($routeFile)) {
            $this->filesystem->ensureDirectoryExists(dirname($routeFile));
            $this->filesystem->put($routeFile, "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n");
        }

        $this->filesystem->append($routeFile, "\n{$group}\n");
        $this->line("<info>Route added:</info> {$route}");
    }

    protected function addPageRoute(): void
    {
        $content = $this->routeFileContent();

        $routeName = "{$this->appConfigName}.{$this->entity}";

        if (str_contains($content, "'{$routeName}'")) {
            $this->warn("Route '{$routeName}' already exists in {$this->routeFileDisplay()} — skipping.");

            return;
        }

        $route = "Route::livewire('{$this->appConfigName}/{$this->entity}', '{$this->componentPrefix}{$this->entity}-page')->name('{$routeName}');";

        if (! $this->confirm("Add page route to {$this->routeFileDisplay()}?\n  <comment>{$route}</comment>", true)) {
            return;
        }

        $this->appendRoute($route);
    }

    protected function createListYaml(): string
    {
        return $this->writeYaml("lists/{$this->entities}-list.yml", $this->generateListYaml());
    }

    protected function createDetailYaml(): string
    {
        return $this->writeYaml("details/{$this->entity}-detail.yml", $this->generateDetailYaml());
    }

    protected function addListRoute(): void
    {
        $content = $this->routeFileContent();

        $listRouteName = "{$this->appConfigName}.{$this->entities}";

        if (str_contains($content, "'{$listRouteName}'")) {
            $this->warn("Route '{$listRouteName}' already exists in {$this->routeFileDisplay()} — skipping.");

            return;
        }

        $listRoute = "Route::livewire('{$this->appConfigName}/{$this->entities}', '{$this->componentPrefix}{$this->entities}-list')->name('{$listRouteName}');";

        if (! $this->confirm("Add list route to {$this->routeFileDisplay()}?\n  <comment>{$listRoute}</comment>", true)) {
            return;
        }

        $this->appendRoute($listRoute);
    }

    /**
     * Whether the detail route is declared in the route file already; remembers
     * its name for the list YAML and the list component when it is.
     */
    protected function detectDetailRoute(): bool
    {
        $detailRouteName = "{$this->appConfigName}.{$this->entity}.detail";

        // Declared in the app's route file, or registered elsewhere (a hand-written route file).
        if (! str_contains($this->routeFileContent(), "'{$detailRouteName}'") && ! Route::has($detailRouteName)) {
            return false;
        }

        $this->detailRouteName = $detailRouteName;

        return true;
    }

    /** Returns true when the detail route exists afterwards (added now or already present). */
    protected function addDetailRoute(): bool
    {
        if ($this->detectDetailRoute()) {
            $this->warn("Route '{$this->detailRouteName}' already exists in {$this->routeFileDisplay()} — skipping.");

            return true;
        }

        $detailRouteName = "{$this->appConfigName}.{$this->entity}.detail";
        $detailRoute = "Route::livewire('{$this->appConfigName}/{$this->entity}/{modelId}', '{$this->componentPrefix}{$this->entity}-detail')->name('{$detailRouteName}');";

        if (! $this->confirm("Add detail route to {$this->routeFileDisplay()}?\n  <comment>{$detailRoute}</comment>\n  <info>Note: The component can also be used as a modal without a dedicated route.</info>", true)) {
            return false;
        }

        $this->appendRoute($detailRoute);
        $this->detailRouteName = $detailRouteName;

        return true;
    }

    /**
     * Declare the detail route on the generated list, next to $detailComponent.
     * Both properties on purpose: the route opens the record and rewrites the URL,
     * the component stays as the fallback when the route is not registered.
     */
    protected function annotateListDetailRoute(string $listBladePath): void
    {
        if ($this->detailRouteName === null || ! $this->filesystem->exists($listBladePath)) {
            return;
        }

        $content = $this->filesystem->get($listBladePath);
        $componentLine = "    public \$detailComponent = '{$this->componentPrefix}{$this->entity}-detail';";

        if (! str_contains($content, $componentLine) || str_contains($content, '$detailRoute')) {
            return;
        }

        $this->filesystem->put($listBladePath, str_replace(
            $componentLine,
            "    public ?string \$detailRoute = '{$this->detailRouteName}';\n\n" . $componentLine,
            $content,
        ));

        $this->line("<info>Detail route declared on:</info> {$listBladePath}");
    }

    /**
     * Append the entry to the last block of every navigation copy. The file is
     * parsed and dumped again rather than appended as text: an installed copy is
     * re-dumped by the install command, so its key order is not the template's
     * and text appended to the end may land behind the wrong key.
     */
    protected function addNavigation(bool $useSingularRoute = false): void
    {
        $navPaths = array_filter(
            array_map(fn(string $base): string => "{$base}/navigation.yml", $this->yamlBasePaths()),
            function (string $navPath): bool {
                if ($this->filesystem->exists($navPath)) {
                    return true;
                }

                $this->warn("Navigation file not found: {$navPath} — skipping.");

                return false;
            },
        );

        if ($navPaths === []) {
            return;
        }

        $routeEntity = $useSingularRoute ? $this->entity : $this->entities;
        $routeName = "{$this->appConfigName}.{$routeEntity}";

        $entry = [
            'title' => Str::headline($this->entities),
            'route' => $routeName,
            'heroicon' => 'rectangle-stack',
        ];

        if (! $useSingularRoute) {
            // newModalRoute wins when registered, newModalComponent stays as the fallback.
            if ($this->detailRouteName !== null) {
                $entry['newModalRoute'] = $this->detailRouteName;
            }

            $entry['newModalComponent'] = "{$this->componentPrefix}{$this->entity}-detail";
        }

        $preview = Yaml::dump([$entry], 10, 2, Yaml::DUMP_COMPACT_NESTED_MAPPING);

        // One confirmation covers every copy (module template + installed project copy).
        if (! $this->confirm("Add navigation entry to {$this->appConfigName} navigation.yml?\n<comment>{$preview}</comment>", true)) {
            return;
        }

        foreach ($navPaths as $navPath) {
            $navigation = Yaml::parse($this->filesystem->get($navPath));

            if (! is_array($navigation) || ! isset($navigation[0]) || ! is_array($navigation[0])) {
                $this->warn("Navigation file has no app block: {$navPath} — skipping.");

                continue;
            }

            $blocks = $navigation[0]['blockMenus'] ?? [];
            $existingRoutes = [];
            foreach ($blocks as $block) {
                foreach ($block['navigations'] ?? [] as $existing) {
                    $existingRoutes[] = $existing['route'] ?? null;
                }
            }

            if (in_array($routeName, $existingRoutes, true)) {
                $this->warn("Navigation entry for '{$routeName}' already exists in {$navPath} — skipping.");

                continue;
            }

            if ($blocks === []) {
                $blocks[] = ['title' => 'Overview', 'navigations' => []];
            }

            $lastBlock = array_key_last($blocks);
            $blocks[$lastBlock]['navigations'][] = $entry;
            $navigation[0]['blockMenus'] = $blocks;

            $this->filesystem->put($navPath, Yaml::dump($navigation, 10, 2, Yaml::DUMP_COMPACT_NESTED_MAPPING));
            $this->line("<info>Navigation added to:</info> {$navPath}");
        }
    }

    /**
     * Whether a column holds a JSON document: the DB type says so (MySQL,
     * PostgreSQL), or — where the DB stores JSON as text (SQLite) — the model
     * casts it to an array, object or collection.
     *
     * @param  array{name: string, type_name: string}  $column
     */
    protected function isJsonColumn(array $column): bool
    {
        if (in_array($this->normalizeDbType($column['type_name']), self::DETAIL_SKIPPED_TYPES, true)) {
            return true;
        }

        if (! isset($this->modelClass) || ! class_exists($this->modelClass)) {
            return false;
        }

        $cast = mb_strtolower((string) ((new $this->modelClass())->getCasts()[$column['name']] ?? ''));

        return in_array($cast, ['array', 'json', 'object', 'collection', 'encrypted:array', 'encrypted:json', 'encrypted:object', 'encrypted:collection'], true)
            || str_contains($cast, 'asarrayobject') || str_contains($cast, 'ascollection');
    }

    /** The DB type without its length/precision (`varchar(255)` → `varchar`), lowercase. */
    protected function normalizeDbType(string $dbType): string
    {
        return mb_strtolower((string) preg_replace('/\(.*\)/', '', $dbType));
    }

    protected function getDetailType(string $dbType): string
    {
        $normalized = $this->normalizeDbType($dbType);

        if (isset(self::TYPE_MAP_DETAIL[$normalized])) {
            return self::TYPE_MAP_DETAIL[$normalized];
        }

        return self::LIST_TO_DETAIL_TYPE[ListColumnIntrospection::columnType($dbType) ?? ''] ?? 'text';
    }

    protected function getListType(string $dbType): ?string
    {
        $normalized = mb_strtolower(preg_replace('/\(.*\)/', '', $dbType));

        if ($normalized === 'json') {
            return null;
        }

        return ListColumnIntrospection::columnType($dbType) ?? 'text';
    }

    protected function guessColumnWidth(string $yamlType): int
    {
        return match ($yamlType) {
            'bool' => 5,
            'number' => 8,
            'date', 'datetime', 'time' => 10,
            default => 15,
        };
    }

    protected function checkFileExists(string $path): bool
    {
        if ($this->filesystem->exists($path)) {
            $this->info("File already exists: {$path}");

            return true;
        }

        return false;
    }
}
