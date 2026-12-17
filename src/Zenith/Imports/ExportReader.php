<?php

namespace Zenith\Imports;

use Exception;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use JsonException;
use Zenith\Achievements\Catalog;

class ExportReader
{
    public const COLLECTIONS = ['user_settings', 'custom_exercises', 'routines', 'weekly_plan', 'weekly_templates', 'workouts', 'weight_entries', 'streak_protections'];

    /** @return array<string, mixed> */
    public function read(string $file): array
    {
        if (! is_file($file) || ! is_readable($file)) {
            throw new InvalidArgumentException('El fichero de exportación no se puede leer.');
        }
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new InvalidArgumentException('El fichero de exportación no se puede leer.');
        }
        try {
            $data = json_decode($contents, true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('El fichero no contiene JSON válido.');
        }
        if (! is_array($data) || ($data['format'] ?? null) !== 'zenith-firestore-export' || ($data['version'] ?? null) !== 1
            || ! is_string($data['owner_uid'] ?? null) || trim($data['owner_uid']) === '' || strlen($data['owner_uid']) > 512 || str_contains($data['owner_uid'], "\0")
            || ! is_string($data['exported_at'] ?? null) || ! self::timestamp($data['exported_at']) || ! is_array($data['collections'] ?? null)) {
            throw new InvalidArgumentException('Formato, versión o cabecera de exportación no válidos.');
        }
        foreach (self::COLLECTIONS as $collection) {
            if (! array_key_exists($collection, $data['collections'])) {
                throw new InvalidArgumentException('La exportación debe contener todas las colecciones, incluso las vacías.');
            }
            $documents = $data['collections'][$collection];
            if (in_array($collection, ['user_settings', 'weekly_plan'], true)) {
                if ($documents !== null && (! is_array($documents) || ($documents !== [] && array_is_list($documents)))) {
                    throw new InvalidArgumentException('Documento único no válido.');
                }
                if ($documents === null) {
                    $documents = [];
                } else {
                    $documents['id'] ??= $data['owner_uid'];
                    $documents = [$documents];
                }
            } elseif (! is_array($documents) || ! array_is_list($documents)) {
                throw new InvalidArgumentException('Las colecciones deben ser listas de documentos.');
            }
            $seen = [];
            foreach ($documents as $document) {
                if (! is_array($document) || ! is_string($document['id'] ?? null) || trim($document['id']) === '' || strlen($document['id']) > 512 || str_contains($document['id'], "\0")
                    || in_array($document['id'], $seen, true)) {
                    throw new InvalidArgumentException('Identificador de documento ausente, duplicado o no válido.');
                }
                $seen[] = $document['id'];
            }
            $data['collections'][$collection] = $documents;
        }
        // Opcionales (las exportaciones anteriores no las tienen): historial del plan (un documento por lunes de entrada
        // en vigor), dispositivos con notificaciones push y salud diaria de Health Connect (un documento por día).
        foreach (['weekly_plan_versions', 'push_devices', 'health_days'] as $optional) {
            if (! array_key_exists($optional, $data['collections'])) {
                continue;
            }
            $versions = $data['collections'][$optional];
            if (! is_array($versions) || ! array_is_list($versions)) {
                throw new InvalidArgumentException('Las colecciones deben ser listas de documentos.');
            }
            $seen = [];
            foreach ($versions as $version) {
                if (! is_array($version) || ! is_string($version['id'] ?? null) || strlen($version['id']) > 512 || in_array($version['id'], $seen, true)) {
                    throw new InvalidArgumentException('Identificador de documento ausente, duplicado o no válido.');
                }
                $seen[] = $version['id'];
            }
        }
        // Opcional: users/{uid}/stats/achievements (niveles de logros ya celebrados).
        if (array_key_exists('achievements_seen', $data['collections'])) {
            $document = $data['collections']['achievements_seen'];
            if ($document !== null && (! is_array($document) || ($document !== [] && array_is_list($document)))) {
                throw new InvalidArgumentException('Documento único no válido.');
            }
        }

        return $data;
    }

    public static function day(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return false;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year);
    }

    public static function timestamp(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1 || ! self::day(substr($value, 0, 10))) {
            return false;
        }
        try {
            $date = Carbon::parse($value);

            return $date->format('Y-m-d\TH:i:s') === substr($value, 0, 19);
        } catch (Exception) {
            return false;
        }
    }

    public static function time(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $value) === 1;
    }

    /** Strip secrets before hashing or retaining any source data.
     */
    public static function stable(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        foreach (['updatedAt', 'mcpKey', 'mcpCreatedAt', 'mcpRevokedAt'] as $key) {
            unset($value[$key]);
        }
        // El `theme: 'dark'` antiguo es ruido; un tema del árbol de logros sí es un ajuste del usuario.
        if (array_key_exists('theme', $value) && ! in_array($value['theme'], array_column(Catalog::themes(), 'id'), true)) {
            unset($value['theme']);
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::stable(...), $value);
    }
}
