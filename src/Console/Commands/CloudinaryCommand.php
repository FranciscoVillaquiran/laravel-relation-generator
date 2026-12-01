<?php

namespace Franciscovillaquiran\LaravelRelationGenerator\Console\Commands;

use Franciscovillaquiran\LaravelRelationGenerator\Cloudinary\CloudinaryRegistry;
use Franciscovillaquiran\LaravelRelationGenerator\Cloudinary\CloudinaryMigrationGenerator;
use Franciscovillaquiran\LaravelRelationGenerator\Generators\CrudGenerator;
use Franciscovillaquiran\LaravelRelationGenerator\Generators\FileChangeTransaction;
use Franciscovillaquiran\LaravelRelationGenerator\Generators\MigrationReader;
use Franciscovillaquiran\LaravelRelationGenerator\Generators\ModelSourceEditor;
use Franciscovillaquiran\LaravelRelationGenerator\Generators\RegisteredApiRouteInspector;
use Franciscovillaquiran\LaravelRelationGenerator\Generators\StructuralSchema\SchemaColumn;
use Franciscovillaquiran\LaravelRelationGenerator\Generators\RelationshipGenerator;
use Franciscovillaquiran\LaravelRelationGenerator\Relations\RelationDefinition;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use ReflectionClass;
use RuntimeException;
use Throwable;

class CloudinaryCommand extends Command
{
    protected $signature = 'lrg:cloudinary {model : Existing model in app/Models} {--field= : Column to store the image URL; created as nullable TEXT if missing}';

    protected $description = 'Enable Cloudinary uploads for one generated CRUD model field';

    public function handle(): int
    {
        $temporaryRoot = null;
        $transaction = null;
        try {
            $modelName = (string) $this->argument('model');
            $field = (string) $this->option('field');
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $modelName) !== 1
                || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $field) !== 1) {
                throw new RuntimeException('Provide a model basename and a valid --field column name.');
            }

            $this->assertSdkAndCredentials();
            $modelClass = 'App\\Models\\' . $modelName;
            $modelPath = app_path('Models' . DIRECTORY_SEPARATOR . $modelName . '.php');
            if (!is_file($modelPath) || !class_exists($modelClass) || !is_subclass_of($modelClass, Model::class)) {
                throw new RuntimeException("Model {$modelName} does not exist as an Eloquent model in app/Models.");
            }
            $reflection = new ReflectionClass($modelClass);
            if ($reflection->isAbstract() || realpath((string) $reflection->getFileName()) !== realpath($modelPath)) {
                throw new RuntimeException("Model {$modelName} does not belong to this Laravel project.");
            }
            $model = $reflection->newInstance();

            $root = base_path();
            $migrationDirectory = database_path('migrations');
            $indexPath = $root . DIRECTORY_SEPARATOR . '.lrg' . DIRECTORY_SEPARATOR . 'lrg-index.json';
            $reader = new MigrationReader();
            $schema = $reader->analyzeCurrent($migrationDirectory, $indexPath, $root);
            $table = $schema->table($model->getTable());
            if ($table === null) {
                throw new RuntimeException("Table {$model->getTable()} does not exist in the migration schema for {$modelName}.");
            }

            $migrationPath = null;
            $migrationSource = null;
            if (isset($table->columns[$field])) {
                if (!$this->isUrlColumn($table->columns[$field])) {
                    throw new RuntimeException(
                        "Column {$modelName}.{$field} already exists with an incompatible type. "
                        . 'LRG will not alter existing columns automatically.'
                    );
                }
            } else {
                $migrationPath = $this->newMigrationPath($migrationDirectory, $table->name, $field);
                $migrationSource = (new CloudinaryMigrationGenerator())->source($table->name, $field);
                $temporaryRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lrg-cloudinary-' . bin2hex(random_bytes(8));
                if (!mkdir($temporaryRoot, 0777, true)) {
                    throw new RuntimeException('Could not prepare Cloudinary staging directory.');
                }
                $stagedMigration = $temporaryRoot . DIRECTORY_SEPARATOR . basename($migrationPath);
                if (file_put_contents($stagedMigration, $migrationSource, LOCK_EX) !== strlen($migrationSource)) {
                    throw new RuntimeException('Could not stage the Cloudinary field migration.');
                }
                $schema = $reader->analyze(
                    array_merge($schema->migrationFiles, [$stagedMigration]),
                    $temporaryRoot . DIRECTORY_SEPARATOR . 'index.json',
                    false
                );
                $table = $schema->table($model->getTable());
                if ($table === null || !isset($table->columns[$field]) || !$this->isUrlColumn($table->columns[$field])) {
                    throw new RuntimeException('The staged Cloudinary migration did not produce the expected URL column.');
                }
            }

            $modelSource = null;
            if (!$model->isFillable($field)) {
                $modelSource = (new ModelSourceEditor())->prepareAddFillableColumns(
                    $modelPath,
                    [$field],
                    $modelName
                );
                if ($modelSource === null) {
                    throw new RuntimeException("Could not make {$modelName}.{$field} fillable for the generated CRUD.");
                }
            }

            $controllerPath = app_path('Http' . DIRECTORY_SEPARATOR . 'Controllers' . DIRECTORY_SEPARATOR
                . 'Api' . DIRECTORY_SEPARATOR . $modelName . 'Controller.php');
            if (!is_file($controllerPath)) {
                throw new RuntimeException("Generated CRUD controller for {$modelName} does not exist.");
            }
            $routeInventory = (new RegisteredApiRouteInspector())->inspect($root);
            $routeEntry = null;
            foreach ($routeInventory['entities'] as $entry) {
                if ($entry['model'] === $modelClass) {
                    $routeEntry = $entry;
                    break;
                }
            }
            if ($routeEntry === null || !isset($routeEntry['operations']['store'], $routeEntry['operations']['update'])) {
                throw new RuntimeException("The generated CRUD routes for {$modelName} must register create and update operations.");
            }

            $registry = new CloudinaryRegistry($root);
            $models = $registry->all();
            $configuredFields = $models[$modelName] ?? [];
            $crud = new CrudGenerator();
            $associations = $crud->inspectGeneratedController(
                $root,
                $modelClass,
                $table,
                $this->associationCandidates($modelClass, $table->name, $schema),
                $configuredFields
            );

            $previousFields = $configuredFields;
            $configuredFields[] = $field;
            $configuredFields = array_values(array_unique($configuredFields));
            sort($configuredFields, SORT_STRING);
            $models[$modelName] = $configuredFields;

            if ($temporaryRoot === null) {
                $temporaryRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lrg-cloudinary-' . bin2hex(random_bytes(8));
                if (!mkdir($temporaryRoot, 0777, true)) {
                    throw new RuntimeException('Could not prepare Cloudinary controller staging directory.');
                }
            }
            $stagedController = $temporaryRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR
                . 'Http' . DIRECTORY_SEPARATOR . 'Controllers' . DIRECTORY_SEPARATOR . 'Api'
                . DIRECTORY_SEPARATOR . $modelName . 'Controller.php';
            if (!mkdir(dirname($stagedController), 0777, true)) {
                throw new RuntimeException('Could not prepare Cloudinary controller staging directory.');
            }
            if (!copy($controllerPath, $stagedController)) {
                throw new RuntimeException('Could not stage the generated CRUD controller.');
            }
            $crud->generateFromTable(
                $temporaryRoot,
                $modelClass,
                $table,
                $schema,
                $associations,
                [],
                $configuredFields,
                $previousFields
            );
            $controller = file_get_contents($stagedController);
            if ($controller === false) {
                throw new RuntimeException('Could not read the generated Cloudinary CRUD controller.');
            }

            $configPath = config_path('cloudinary.php');
            $config = $this->configSource();
            if (file_exists($configPath)) {
                if (!is_file($configPath) || is_link($configPath) || file_get_contents($configPath) !== $config) {
                    throw new RuntimeException('config/cloudinary.php already exists with content not managed by LRG.');
                }
            }

            $changes = [
                $registry->path() => $registry->encode($models),
                $controllerPath => $controller,
            ];
            if ($modelSource !== null) {
                $changes[$modelPath] = $modelSource;
            }
            if ($migrationPath !== null && $migrationSource !== null) {
                $changes[$migrationPath] = $migrationSource;
                $indexContents = file_get_contents($indexPath);
                if ($indexContents === false) {
                    throw new RuntimeException("Could not read the structural migration index: {$indexPath}");
                }
                $changes[$indexPath] = $indexContents;
            }
            if (!is_file($configPath)) {
                $changes[$configPath] = $config;
            }
            $transaction = new FileChangeTransaction();
            $transaction->apply($changes);
            if ($migrationPath !== null) {
                $reader->analyze($migrationDirectory, $indexPath, $root);
                $reader->analyzeCurrent($migrationDirectory, $indexPath, $root);
            }
            foreach ($changes as $path => $contents) {
                if ($path === $indexPath && $migrationPath !== null) {
                    continue;
                }
                if (!is_file($path) || file_get_contents($path) !== $contents) {
                    throw new RuntimeException("Could not verify Cloudinary configuration output: {$path}");
                }
            }
            $transaction->commit();
            $transaction = null;

            $this->info("Cloudinary enabled for {$modelName}.{$field}.");
            if ($migrationPath !== null) {
                $this->line('Migration created: ' . $migrationPath);
                $this->warn('Run php artisan migrate before using Cloudinary uploads.');
            }
            if ($modelSource !== null) {
                $this->line("Updated \$fillable on {$modelName}.");
            }
            return self::SUCCESS;
        } catch (Throwable $exception) {
            if ($transaction !== null) {
                try {
                    $transaction->rollback();
                } catch (Throwable $rollbackException) {
                    $this->error('Cloudinary setup failed: ' . $exception->getMessage()
                        . ' Rollback failed: ' . $rollbackException->getMessage());
                    return self::FAILURE;
                }
            }
            $this->error($exception->getMessage());
            return self::FAILURE;
        } finally {
            if ($temporaryRoot !== null && is_dir($temporaryRoot)) {
                $this->removeTemporaryDirectory($temporaryRoot);
            }
        }
    }

    private function assertSdkAndCredentials(): void
    {
        if (!class_exists(\Cloudinary\Cloudinary::class) || !class_exists(\Cloudinary\Api\Upload\UploadApi::class)) {
            throw new RuntimeException('Cloudinary PHP SDK is missing. Install it manually with composer require cloudinary/cloudinary_php.');
        }
        foreach ([
            'cloud_name' => 'CLOUDINARY_CLOUD_NAME',
            'api_key' => 'CLOUDINARY_API_KEY',
            'api_secret' => 'CLOUDINARY_API_SECRET',
        ] as $key => $environmentKey) {
            $value = config('cloudinary.' . $key) ?? env($environmentKey);
            if (!is_string($value) || trim($value) === '') {
                throw new RuntimeException("Cloudinary credential {$environmentKey} is not configured.");
            }
        }
    }

    private function configSource(): string
    {
        return "<?php\n\nreturn [\n"
            . "    'cloud_name' => env('CLOUDINARY_CLOUD_NAME'),\n"
            . "    'api_key' => env('CLOUDINARY_API_KEY'),\n"
            . "    'api_secret' => env('CLOUDINARY_API_SECRET'),\n"
            . "];\n";
    }

    private function isUrlColumn(SchemaColumn $column): bool
    {
        return in_array($column->type, ['text', 'mediumText', 'longText'], true)
            || ($column->type === 'string' && ($column->length === null || $column->length >= 255));
    }

    private function newMigrationPath(string $migrationDirectory, string $table, string $field): string
    {
        $timestamp = new \DateTimeImmutable();
        do {
            $name = $timestamp->format('Y_m_d_His') . "_add_{$field}_to_{$table}_table.php";
            $path = $migrationDirectory . DIRECTORY_SEPARATOR . $name;
            $timestamp = $timestamp->modify('+1 second');
        } while (file_exists($path));

        return $path;
    }

    private function associationCandidates(string $modelClass, string $tableName, $schema): array
    {
        $modelsPath = app_path('Models');
        $available = [];
        foreach (glob($modelsPath . DIRECTORY_SEPARATOR . '*.php') ?: [] as $path) {
            $name = pathinfo($path, PATHINFO_FILENAME);
            $class = 'App\\Models\\' . $name;
            if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if (!$reflection->isAbstract() && realpath((string) $reflection->getFileName()) === realpath($path)) {
                $instance = $reflection->newInstance();
                $available[$instance->getTable()] = get_class($instance);
            }
        }

        $candidates = [];
        $generator = new RelationshipGenerator();
        foreach ($schema->relations as $relation) {
            if ($relation->cardinality !== 'N:M') {
                continue;
            }
            $otherTable = null;
            if ($relation->sourceTable === $tableName) {
                $otherTable = $relation->targetTable;
            } elseif ($relation->targetTable === $tableName) {
                $otherTable = $relation->sourceTable;
            }
            if ($otherTable === null || !isset($available[$otherTable])) {
                continue;
            }
            $isSource = $relation->sourceTable === $tableName;
            $definition = new RelationDefinition(
                modelA: $isSource ? $modelClass : $available[$otherTable],
                modelB: $isSource ? $available[$otherTable] : $modelClass,
                cardinality: 'N:M',
                modelATable: $isSource ? $tableName : $otherTable,
                modelBTable: $isSource ? $otherTable : $tableName,
            );
            $names = $generator->relationNames($definition);
            $candidates[] = [
                'relatedModelClass' => $available[$otherTable],
                'relation' => $isSource ? $names['relationA'] : $names['relationB'],
            ];
        }
        return $candidates;
    }

    private function removeTemporaryDirectory(string $path): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
