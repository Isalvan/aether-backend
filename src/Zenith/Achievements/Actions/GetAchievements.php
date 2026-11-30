<?php

namespace Zenith\Achievements\Actions;

use Platform\Identity\Models\User;
use Zenith\Achievements\AchievementEngine;
use Zenith\Achievements\Catalog;
use Zenith\Achievements\Models\Achievement;

/**
 * Logros calculados desde el historial con el catálogo y el motor de la aplicación,
 * junto a los niveles ya guardados por la sincronización.
 */
class GetAchievements
{
    public function __construct(private AchievementHistory $history, private AchievementEngine $engine) {}

    /** @return array{data: list<array<string, mixed>>, meta: array<string, mixed>} */
    public function execute(string $userId): array
    {
        User::query()->whereKey($userId)->firstOrFail();
        $result = $this->engine->evaluate($this->history->execute($userId));
        $saved = Achievement::query()->where('user_id', $userId)->orderBy('level')->get()->groupBy('achievement_code');
        $data = [];
        foreach (Catalog::achievements() as $definition) {
            $item = $result['achievements'][$definition['id']];
            $unlocked = [];
            foreach ($saved->get($definition['id'], []) as $achievement) {
                $unlocked[] = ['level' => $achievement->level, 'achieved_at' => $achievement->achieved_at->toISOString()];
            }
            $data[] = [
                'code' => $definition['id'], 'name' => $definition['name'], 'family' => $definition['family'], 'icon' => $definition['icon'],
                'description' => $definition['description'], 'secret' => $definition['secret'] ?? false, 'composite' => $definition['composite'] ?? false,
                'thresholds' => $definition['thresholds'], 'unit' => $definition['unit'] ?? null, 'divisor' => $definition['divisor'] ?? null,
                'level_labels' => $definition['levelLabels'] ?? null,
                'level' => $item['level'], 'max_level' => $item['maxLevel'], 'value' => $item['value'], 'level_dates' => $item['levelDates'],
                'next_threshold' => $item['nextThreshold'], 'current' => $item['current'], 'target' => $item['target'],
                'progress_unit' => $item['unit'], 'progress_label' => $item['progressLabel'], 'ratio' => $item['ratio'],
                'unlocked' => $unlocked,
            ];
        }

        return ['data' => $data, 'meta' => [
            'summary' => ['unlocked' => $result['summary']['unlocked'], 'total' => $result['summary']['total'],
                'levels' => $result['summary']['levels'], 'max_levels' => $result['summary']['maxLevels']],
            'tree' => ['unlocked' => $result['tree']['unlockedCount'], 'total' => $result['tree']['total'], 'branches' => Catalog::treeBranches(),
                'nodes' => array_map(fn (array $node): array => ['id' => $node['id'], 'branch' => $node['branch'], 'name' => $node['name'],
                    'reward' => $node['reward'], 'requirements' => $node['requirements'], 'unlocked' => $node['unlocked']], $result['tree']['nodes'])],
            'levels' => Catalog::levels(),
            'families' => Catalog::families(),
        ]];
    }
}
