<?php

namespace Zenith\Imports;

class ImportReport
{
    /** @var array<string, array<string, int>> */
    public array $collections = [];

    /** @var array<string, array{count: int, examples: list<string>}> */
    public array $issues = [];

    /** @var array<string, int> */
    public array $sourceTotals = ['strength_sessions' => 0, 'cardio_sessions' => 0, 'completed_sets' => 0, 'weight_entries' => 0];

    /** @var array<string, int> */
    public array $destinationTotals = [];

    public int $omissions = 0;

    public function __construct(public string $weightUnit, public bool $dryRun, public bool $prune)
    {
        foreach ([...ExportReader::COLLECTIONS, 'exercise_snapshots'] as $name) {
            $this->collections[$name] = array_fill_keys(['read', 'created', 'updated', 'unchanged', 'omitted', 'foreign', 'missing', 'pruned'], 0);
        }
    }

    public function count(string $collection, string $counter, int $count = 1): void
    {
        $this->collections[$collection][$counter] += $count;
    }

    public function issue(string $type, string $id, bool $omitted = false): void
    {
        $this->issues[$type] ??= ['count' => 0, 'examples' => []];
        $this->issues[$type]['count']++;
        // Free-form identifiers can themselves contain personal data.
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1) {
            $id = '#'.substr(hash('sha256', $id), 0, 12);
        }
        if (count($this->issues[$type]['examples']) < 5 && ! in_array($id, $this->issues[$type]['examples'], true)) {
            $this->issues[$type]['examples'][] = $id;
        }
        if ($omitted) {
            $this->omissions++;
        }
    }

    public function omit(string $collection, string $id, string $reason): void
    {
        $this->count($collection, 'omitted');
        $this->issue($collection.': '.$reason, $id, true);
    }

    /** @return array<string, mixed> */
    public function payload(bool $examples = true): array
    {
        $issues = $this->issues;
        ksort($issues);
        if (! $examples) {
            foreach ($issues as &$issue) {
                $issue['examples'] = [];
            }
            unset($issue);
        }

        return ['weight_unit' => $this->weightUnit, 'dry_run' => $this->dryRun, 'prune' => $this->prune,
            'collections' => $this->collections, 'issues' => $issues, 'omissions' => $this->omissions,
            'source_totals' => $this->sourceTotals, 'destination_totals' => $this->destinationTotals];
    }
}
