<?php

namespace Franciscovillaquiran\LaravelRelationGenerator\Generators;

use Franciscovillaquiran\LaravelRelationGenerator\Generators\StructuralSchema\DatabaseSchema;
use Franciscovillaquiran\LaravelRelationGenerator\Generators\StructuralSchema\SchemaTable;
use Illuminate\Support\Str;
use RuntimeException;

class CrudGenerator
{
    /**
     * Verify the controller against the same source templates used to generate it.
     *
     * @param list<array{relatedModelClass: string, relation: string}> $possibleAssociations
     * @return list<array{relatedModelClass: string, relation: string}>
     */
    public function inspectGeneratedController(
        string $projectRoot,
        string $modelClass,
        SchemaTable $table,
        array $possibleAssociations,
        array $cloudinaryFields = []
    ): array {
        $name = $this->modelBasename($modelClass);
        $path = rtrim($projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'app'
            . DIRECTORY_SEPARATOR . 'Http' . DIRECTORY_SEPARATOR . 'Controllers'
            . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . $name . 'Controller.php';
        $source = @file_get_contents($path);
        if ($source === false) {
            throw new RuntimeException("CRUD controller for {$modelClass} is missing or unreadable: {$path}");
        }
        $timestamps = isset($table->columns['created_at'], $table->columns['updated_at']);
        $variants = [[]];
        foreach ($possibleAssociations as $association) {
            $variants[] = [$association];
        }
        foreach ($variants as $associations) {
            if ($source === $this->controllerSource($modelClass, $name, $associations, $timestamps, $cloudinaryFields)) {
                return $associations;
            }
        }
        throw new RuntimeException("CRUD controller for {$modelClass} is not an unchanged supported LRG-generated controller: {$path}");
    }

    public function generateFromTable(
        string $projectRoot,
        string $modelClass,
        SchemaTable $table,
        DatabaseSchema $schema,
        array $associations = [],
        array $legacyAssociations = [],
        array $cloudinaryFields = [],
        array $previousCloudinaryFields = []
    ): bool {
        $modelBasename = $this->modelBasename($modelClass);
        $controllerPath = rtrim($projectRoot, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Http'
            . DIRECTORY_SEPARATOR . 'Controllers' . DIRECTORY_SEPARATOR . 'Api'
            . DIRECTORY_SEPARATOR . $modelBasename . 'Controller.php';
        $hasTimestamps = isset($table->columns['created_at'], $table->columns['updated_at']);
        $source = $this->controllerSource($modelClass, $modelBasename, $associations, $hasTimestamps, $cloudinaryFields);
        $basicSource = $associations === []
            ? $source
            : $this->controllerSource($modelClass, $modelBasename, [], $hasTimestamps, $cloudinaryFields);
        $legacyBasicSource = $hasTimestamps
            ? $basicSource
            : $this->controllerSource($modelClass, $modelBasename, [], true, $cloudinaryFields);
        $unconfiguredSource = $this->controllerSource($modelClass, $modelBasename, $associations, $hasTimestamps);
        $unconfiguredBasicSource = $associations === []
            ? $unconfiguredSource
            : $this->controllerSource($modelClass, $modelBasename, [], $hasTimestamps);
        $previousCloudinarySource = $this->controllerSource(
            $modelClass,
            $modelBasename,
            $associations,
            $hasTimestamps,
            $previousCloudinaryFields
        );
        $previousCloudinaryBasicSource = $associations === []
            ? $previousCloudinarySource
            : $this->controllerSource(
                $modelClass,
                $modelBasename,
                [],
                $hasTimestamps,
                $previousCloudinaryFields
            );
        $legacyAssociationSource = $legacyAssociations === []
            ? null
            : $this->legacyAssociationControllerSource(
                $modelClass,
                $modelBasename,
                $legacyAssociations,
                $hasTimestamps
            );

        if (is_file($controllerPath)) {
            $existing = file_get_contents($controllerPath);
            if ($existing === $source) {
                return false;
            }
            if ($existing !== $basicSource
                && $existing !== $legacyBasicSource
                && $existing !== $unconfiguredSource
                && $existing !== $unconfiguredBasicSource
                && $existing !== $previousCloudinarySource
                && $existing !== $previousCloudinaryBasicSource
                && $existing !== $legacyAssociationSource) {
                throw new RuntimeException(
                    "Controller {$controllerPath} already exists and is not an unchanged LRG-generated controller."
                );
            }
        }

        $directory = dirname($controllerPath);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException("Could not create controller directory: {$directory}");
        }
        try {
            token_get_all($source, TOKEN_PARSE);
        } catch (\ParseError $exception) {
            throw new RuntimeException("Generated controller has invalid PHP: {$controllerPath}", 0, $exception);
        }

        $temporaryPath = tempnam($directory, '.lrg-controller-');
        if ($temporaryPath === false) {
            throw new RuntimeException("Could not prepare generated controller: {$controllerPath}");
        }
        try {
            $written = file_put_contents($temporaryPath, $source, LOCK_EX);
            if ($written !== strlen($source) || file_get_contents($temporaryPath) !== $source) {
                throw new RuntimeException("Could not verify generated controller: {$controllerPath}");
            }
            if (!@rename($temporaryPath, $controllerPath)) {
                throw new RuntimeException("Could not install generated controller: {$controllerPath}");
            }
        } finally {
            if (is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }

        return true;
    }

    private function controllerSource(
        string $modelClass,
        string $modelBasename,
        array $associations,
        bool $hasTimestamps,
        array $cloudinaryFields = []
    ): string
    {
        foreach ($cloudinaryFields as $field) {
            if (!is_string($field) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $field) !== 1) {
                throw new RuntimeException('Invalid Cloudinary field name in CRUD generation.');
            }
        }
        $cloudinaryFields = array_values(array_unique($cloudinaryFields));
        sort($cloudinaryFields, SORT_STRING);
        $modelClass = '\\' . ltrim($modelClass, '\\');
        if (!str_contains(ltrim($modelClass, '\\'), '\\')) {
            $modelClass = '\\App\\Models\\' . ltrim($modelClass, '\\');
        }
        $modelImport = ltrim($modelClass, '\\');
        $resourceController = $modelBasename . 'Controller';
        $hasAssociations = $associations !== [];
        $hasCloudinary = $cloudinaryFields !== [];
        $usesData = $hasAssociations || $hasCloudinary;
        $inputData = $usesData ? "        \$data = \$request->all();\n" : '';
        $decodeRelatedIds = $hasCloudinary
            ? "        if (is_string(\$relatedIds)) {\n"
                . "            \$decodedRelatedIds = json_decode(\$relatedIds, true);\n"
                . "            if (is_array(\$decodedRelatedIds)) {\n"
                . "                \$relatedIds = \$decodedRelatedIds;\n"
                . "            }\n"
                . "        }\n"
            : '';
        $associationInput = $hasAssociations
            ? "        \$hasRelatedIds = array_key_exists('related_ids', \$data);\n"
                . "        \$relatedIds = \$data['related_ids'] ?? [];\n"
                . $decodeRelatedIds
                . "        unset(\$data['related_ids']);\n"
            : '';
        $cloudinaryInput = '';
        foreach ($cloudinaryFields as $field) {
            $quotedField = var_export($field, true);
            $cloudinaryInput .= "        unset(\$data[{$quotedField}]);\n"
                . "        if (\$request->hasFile({$quotedField})) {\n"
                . "            \$data[{$quotedField}] = \$imageService->upload(\$request->file({$quotedField}));\n"
                . "        }\n";
        }
        $serviceType = '\\Franciscovillaquiran\\LaravelRelationGenerator\\Cloudinary\\CloudinaryImageService';
        $storeSignature = $hasCloudinary
            ? "    public function store(Request \$request, {$serviceType} \$imageService)\n"
            : "    public function store(Request \$request)\n";
        $updateSignature = $hasCloudinary
            ? "    public function update(Request \$request, {$serviceType} \$imageService, string \$id)\n"
            : "    public function update(Request \$request, string \$id)\n";
        $requestInput = $usesData ? "\$data" : "\$request->all()";
        $storeOperation = $hasTimestamps
            ? "        \$record = {$modelClass}::create({$requestInput});\n"
            : "        \$record = new {$modelClass}();\n"
                . "        \$record->timestamps = false;\n"
                . "        \$record->fill({$requestInput});\n"
                . "        \$record->save();\n";
        $updateTimestamp = $hasTimestamps ? '' : "        \$record->timestamps = false;\n";
        $storeRelatedSync = '';
        $storeRelatedResponse = '$record';
        $updateRelatedInput = '';
        $updateRelatedSync = '';
        $updateRelatedResponse = '$record';
        $associationActions = '';
        foreach ($associations as $association) {
            $relatedModelClass = (string) ($association['relatedModelClass'] ?? '');
            $relatedModelBasename = $this->modelBasename($relatedModelClass);
            $relation = (string) ($association['relation'] ?? '');
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $relation) !== 1) {
                throw new RuntimeException("Invalid Eloquent relationship method: {$relation}");
            }

            $methodSuffix = Str::studly($relatedModelBasename);
            $parentVariable = '$' . Str::camel(
                Str::singular(Str::plural(Str::snake($modelBasename)))
            );
            $storeRelatedSync = "        if (\$hasRelatedIds) {\n"
                . "            \$record->{$relation}()->sync(\$relatedIds);\n"
                . "        }\n";
            $storeRelatedResponse = "\$hasRelatedIds ? \$record->load("
                . var_export($relation, true) . ") : \$record";
            $updateRelatedInput = "        \$hasRelatedIds = array_key_exists('related_ids', \$data);\n"
                . "        \$relatedIds = \$data['related_ids'] ?? [];\n"
                . $decodeRelatedIds
                . "        unset(\$data['related_ids']);\n";
            $updateRelatedSync = "        if (\$hasRelatedIds) {\n"
                . "            \$record->{$relation}()->sync(\$relatedIds);\n"
                . "        }\n";
            $updateRelatedResponse = "\$hasRelatedIds ? \$record->load("
                . var_export($relation, true) . ") : \$record";
            $associationActions .=
                "    public function sync{$methodSuffix}(Request \$request, string {$parentVariable})\n"
                . "    {\n"
                . "        \$record = {$modelClass}::findOrFail({$parentVariable});\n"
                . "        \$record->{$relation}()->sync(\$request->input('related_ids', []));\n"
                . "        return response()->json(\$record->load(" . var_export($relation, true) . "));\n"
                . "    }\n\n";
        }
        if (!$hasAssociations) {
            $storeRelatedResponse = '$record';
            $updateRelatedResponse = '$record';
        }

        return "<?php\n\n"
            . "// LRG generated controller; do not edit this file manually.\n"
            . "namespace App\\Http\\Controllers\\Api;\n\n"
            . "use Illuminate\\Http\\Request;\n"
            . "use {$modelImport};\n\n"
            . "class {$resourceController}\n{\n"
            . "    public function index()\n    {\n"
            . "        return response()->json({$modelClass}::all());\n"
            . "    }\n\n"
            . $storeSignature
            . "    {\n"
            . $inputData
            . $associationInput
            . $cloudinaryInput
            . $storeOperation
            . $storeRelatedSync
            . "        return response()->json({$storeRelatedResponse}, 201);\n"
            . "    }\n\n"
            . "    public function show(string \$id)\n    {\n"
            . "        return response()->json({$modelClass}::findOrFail(\$id));\n"
            . "    }\n\n"
            . $updateSignature
            . "    {\n"
            . "        \$record = {$modelClass}::findOrFail(\$id);\n"
            . $updateTimestamp
            . $inputData
            . $updateRelatedInput
            . $cloudinaryInput
            . "        \$record->update({$requestInput});\n"
            . $updateRelatedSync
            . "        return response()->json({$updateRelatedResponse});\n"
            . "    }\n\n"
            . "    public function destroy(string \$id)\n    {\n"
            . "        \$record = {$modelClass}::findOrFail(\$id);\n"
            . "        \$record->delete();\n"
            . "        return response()->noContent();\n"
            . "    }\n"
            . $associationActions
            . "}\n";
    }

    private function legacyAssociationControllerSource(
        string $modelClass,
        string $modelBasename,
        array $associations,
        bool $hasTimestamps
    ): string {
        $modelClass = '\\' . ltrim($modelClass, '\\');
        if (!str_contains(ltrim($modelClass, '\\'), '\\')) {
            $modelClass = '\\App\\Models\\' . ltrim($modelClass, '\\');
        }
        $associationActions = '';
        foreach ($associations as $association) {
            $relatedModelClass = (string) ($association['relatedModelClass'] ?? '');
            $relatedModelBasename = $this->modelBasename($relatedModelClass);
            $relation = (string) ($association['relation'] ?? '');
            $parentVariable = '$' . Str::camel(Str::singular(Str::plural(Str::snake($modelBasename))));
            $relatedVariable = '$' . Str::camel(Str::singular(Str::plural(Str::snake($relatedModelBasename))));
            $relatedModelClass = '\\' . ltrim($relatedModelClass, '\\');
            if (!str_contains(ltrim($relatedModelClass, '\\'), '\\')) {
                $relatedModelClass = '\\App\\Models\\' . ltrim($relatedModelClass, '\\');
            }
            $methodSuffix = Str::studly($relatedModelBasename);
            $associationActions .=
                "    public function attach{$methodSuffix}(string {$parentVariable}, string {$relatedVariable})\n"
                . "    {\n"
                . "        \$parentRecord = {$modelClass}::findOrFail({$parentVariable});\n"
                . "        \$relatedRecord = {$relatedModelClass}::findOrFail({$relatedVariable});\n"
                . "        \$parentRecord->{$relation}()->syncWithoutDetaching([\$relatedRecord->getKey()]);\n"
                . "        return response()->json(\$parentRecord->load(" . var_export($relation, true) . "), 201);\n"
                . "    }\n\n"
                . "    public function detach{$methodSuffix}(string {$parentVariable}, string {$relatedVariable})\n"
                . "    {\n"
                . "        \$parentRecord = {$modelClass}::findOrFail({$parentVariable});\n"
                . "        \$relatedRecord = {$relatedModelClass}::findOrFail({$relatedVariable});\n"
                . "        \$parentRecord->{$relation}()->detach(\$relatedRecord->getKey());\n"
                . "        return response()->noContent();\n"
                . "    }\n\n";
        }

        $storeOperation = $hasTimestamps
            ? "        \$record = {$modelClass}::create(\$request->all());\n"
            : "        \$record = new {$modelClass}();\n"
                . "        \$record->timestamps = false;\n"
                . "        \$record->fill(\$request->all());\n"
                . "        \$record->save();\n";
        $updateTimestamp = $hasTimestamps ? '' : "        \$record->timestamps = false;\n";

        return "<?php\n\n"
            . "// LRG generated controller; do not edit this file manually.\n"
            . "namespace App\\Http\\Controllers\\Api;\n\n"
            . "use Illuminate\\Http\\Request;\n"
            . "use " . ltrim($modelClass, '\\') . ";\n\n"
            . "class {$modelBasename}Controller\n{\n"
            . "    public function index()\n"
            . "    {\n"
            . "        return response()->json({$modelClass}::all());\n"
            . "    }\n\n"
            . "    public function store(Request \$request)\n"
            . "    {\n"
            . $storeOperation
            . "        return response()->json(\$record, 201);\n"
            . "    }\n\n"
            . "    public function show(string \$id)\n"
            . "    {\n"
            . "        return response()->json({$modelClass}::findOrFail(\$id));\n"
            . "    }\n\n"
            . "    public function update(Request \$request, string \$id)\n"
            . "    {\n"
            . "        \$record = {$modelClass}::findOrFail(\$id);\n"
            . $updateTimestamp
            . "        \$record->update(\$request->all());\n"
            . "        return response()->json(\$record);\n"
            . "    }\n\n"
            . "    public function destroy(string \$id)\n"
            . "    {\n"
            . "        \$record = {$modelClass}::findOrFail(\$id);\n"
            . "        \$record->delete();\n"
            . "        return response()->noContent();\n"
            . "    }\n"
            . $associationActions
            . "}\n";
    }

    private function modelBasename(string $modelClass): string
    {
        $parts = explode('\\', ltrim($modelClass, '\\'));
        foreach ($parts as $part) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $part) !== 1) {
                throw new RuntimeException("Invalid model class name: {$modelClass}");
            }
        }

        if ($parts === [] || end($parts) === '') {
            throw new RuntimeException("Invalid model class name: {$modelClass}");
        }

        return end($parts);
    }
}
