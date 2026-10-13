<?php

namespace Zenith\Achievements\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Achievements\Models\Achievement;

class GetAchievements
{
    public function __construct(private AchievementMetrics $metrics) {}

    /** @return list<array<string, mixed>> */
    public function execute(string $userId): array
    {
        return DB::transaction(function () use ($userId): array {
            User::query()->whereKey($userId)->sharedLock()->firstOrFail();
            $values = $this->metrics->execute($userId);
            $saved = Achievement::query()->where('user_id', $userId)->orderBy('level')->get()->groupBy('achievement_code');
            $result = [];
            foreach (config('zenith.achievements') as $code => $definition) {
                $value = $values[$definition['metric']] ?? 0;
                $tiers = $definition['tiers'];
                $level = count(array_filter($tiers, static fn ($tier) => $value >= $tier));
                $unlocked = [];
                foreach ($saved->get($code, []) as $achievement) {
                    $unlocked[] = ['level' => $achievement->level, 'tier' => $achievement->context['tier'] ?? ($tiers[$achievement->level - 1] ?? null),
                        'achieved_at' => $achievement->achieved_at->toISOString()];
                }
                $result[] = ['code' => $code, 'name' => $definition['name'], 'metric' => $definition['metric'], 'value' => $value,
                    'tiers' => $tiers, 'level' => $level, 'next_tier' => $tiers[$level] ?? null, 'unlocked' => $unlocked];
            }

            return $result;
        });
    }
}
