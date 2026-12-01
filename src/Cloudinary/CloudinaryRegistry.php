<?php

namespace Franciscovillaquiran\LaravelRelationGenerator\Cloudinary;

use RuntimeException;

class CloudinaryRegistry
{
    private const RELATIVE_PATH = '.lrg/cloudinary.json';

    public function __construct(private string $projectRoot)
    {
    }

    public function path(): string
    {
        return rtrim($this->projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, self::RELATIVE_PATH);
    }

    /** @return array<string, list<string>> */
    public function all(): array
    {
        $path = $this->path();
        if (!is_file($path)) {
            return [];
        }
        if (is_link($path)) {
            throw new RuntimeException('Cloudinary registry must not be a symbolic link.');
        }
        $json = file_get_contents($path);
        if ($json === false) {
            throw new RuntimeException('Could not read the Cloudinary registry.');
        }
        try {
            $registry = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('The Cloudinary registry contains invalid JSON.', 0, $exception);
        }
        if (!is_array($registry) || array_keys($registry) !== ['format_version', 'cloudinary']
            || $registry['format_version'] !== 1 || !is_array($registry['cloudinary'])) {
            throw new RuntimeException('The Cloudinary registry has an unsupported structure.');
        }
        $models = [];
        foreach ($registry['cloudinary'] as $model => $fields) {
            if (!is_string($model) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $model) !== 1
                || !is_array($fields) || $fields === []) {
                throw new RuntimeException('The Cloudinary registry contains an invalid model entry.');
            }
            foreach ($fields as $field) {
                if (!is_string($field) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $field) !== 1) {
                    throw new RuntimeException("The Cloudinary registry contains an invalid field for {$model}.");
                }
            }
            if (count(array_unique($fields)) !== count($fields)) {
                throw new RuntimeException("The Cloudinary registry contains duplicate fields for {$model}.");
            }
            sort($fields, SORT_STRING);
            $models[$model] = $fields;
        }
        ksort($models, SORT_STRING);
        return $models;
    }

    /** @param array<string, list<string>> $models */
    public function encode(array $models): string
    {
        foreach ($models as $model => &$fields) {
            if (!is_string($model) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $model) !== 1
                || !is_array($fields) || $fields === []) {
                throw new RuntimeException('Cannot write an invalid Cloudinary registry entry.');
            }
            foreach ($fields as $field) {
                if (!is_string($field) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $field) !== 1) {
                    throw new RuntimeException("Cannot write an invalid Cloudinary field for {$model}.");
                }
            }
            $fields = array_values(array_unique($fields));
            sort($fields, SORT_STRING);
        }
        unset($fields);
        ksort($models, SORT_STRING);

        return json_encode(
            ['format_version' => 1, 'cloudinary' => (object) $models],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
    }
}
