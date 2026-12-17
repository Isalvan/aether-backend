<?php

namespace Zenith\Achievements;

use RuntimeException;

/**
 * Catálogo de logros de la app (src/stat-logic.ts de zenith-fit) en resources/zenith/achievements.json:
 * 33 logros en 6 familias y 4 niveles, y los diez nodos del árbol. `themes` se conserva para los ajustes.
 */
class Catalog
{
    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    /** @return array<string, mixed> */
    public static function data(): array
    {
        if (self::$data === null) {
            $json = file_get_contents(resource_path('zenith/achievements.json'));
            if ($json === false) {
                throw new RuntimeException('No se puede leer el catálogo de logros.');
            }
            self::$data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        }

        return self::$data;
    }

    /** @return list<array<string, mixed>> */
    public static function achievements(): array
    {
        return self::data()['achievements'];
    }

    /** @return array<string, array<string, mixed>> */
    public static function byId(): array
    {
        return array_column(self::achievements(), null, 'id');
    }

    /** @return list<array{level: int, roman: string, name: string, rank: string}> */
    public static function levels(): array
    {
        return self::data()['levels'];
    }

    /** @return list<array{id: string, name: string}> */
    public static function families(): array
    {
        return self::data()['families'];
    }

    /** @return list<array<string, mixed>> */
    public static function treeBranches(): array
    {
        return self::data()['tree_branches'];
    }

    /** @return list<array{id: string, name: string, swatch: list<string>}> */
    public static function themes(): array
    {
        return self::data()['themes'];
    }

    /** @return list<array{id: string, branch: string, name: string}> */
    public static function treeNodes(): array
    {
        return self::data()['tree_nodes'];
    }
}
