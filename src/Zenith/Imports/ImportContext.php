<?php

namespace Zenith\Imports;

use Closure;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\Identity\Models\User;
use Zenith\Imports\Models\ImportMapping;
use Zenith\Imports\Models\ImportRun;

class ImportContext
{
    /** @var array<string, list<string>> */
    public array $seen = [];

    /** @var array<string, string> */
    public array $exercises = [];

    /** @var array<string, string|null> */
    public array $exerciseAliases = [];

    /** @var array<string, string> */
    public array $routines = [];

    public string $effortScale = 'rpe';

    public function __construct(public User $user, public string $ownerUid, public string $timezone, public string $exportedAt, public ImportReport $report, public ?ImportRun $run) {}

    public function mapping(string $entity, string $id): ?ImportMapping
    {
        return ImportMapping::query()->where('source', ImportRun::SOURCE_ZENITH_FIRESTORE)->where('user_id', $this->user->id)
            ->where('source_entity', $entity)->where('source_id', $id)->first();
    }

    /** The writer receives the existing mapping and must scope every target lookup to the account.
     * @param  array<string, mixed>  $source
     * @param  Closure(?ImportMapping): Model  $write
     */
    public function sync(string $entity, string $id, array $source, Closure $write, bool $targetExists): string
    {
        $this->seen[$entity][] = $id;
        $mapping = $this->mapping($entity, $id);
        $hash = hash('sha256', json_encode(ExportReader::stable(['document' => $source, 'weight_unit' => $this->report->weightUnit,
            'timezone' => $this->timezone]), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        if ($mapping !== null && $mapping->source_hash === $hash && $targetExists) {
            $this->report->count($entity, 'unchanged');

            return $mapping->target_id;
        }
        $target = $write($mapping);
        $this->report->count($entity, $mapping === null || ! $targetExists ? 'created' : 'updated');
        // Preserve provenance (including legacy null) until the correspondence changes target.
        if ($mapping === null || $mapping->target_table !== $target->getTable() || $mapping->target_id !== (string) $target->getKey()) {
            $createdByImport = $target->wasRecentlyCreated;
        } else {
            $createdByImport = $mapping->created_by_import;
        }
        $mapping ??= new ImportMapping;
        $mapping->fill(['source' => ImportRun::SOURCE_ZENITH_FIRESTORE, 'user_id' => $this->user->id, 'source_entity' => $entity,
            'source_id' => $id, 'target_table' => $target->getTable(), 'target_id' => (string) $target->getKey(),
            'source_hash' => $hash, 'migration_run_id' => $this->run?->id, 'created_by_import' => $createdByImport]);
        $mapping->save();

        return (string) $target->getKey();
    }

    public function number(mixed $value, float $min, float $max, int $decimals, string $id, string $field): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < $min || (float) $value > $max) {
            $this->report->issue('valor inválido: '.$field, $id, true);

            return null;
        }

        $rounded = round((float) $value, $decimals, PHP_ROUND_HALF_UP);
        if ($rounded !== (float) $value) {
            $this->report->issue('precisión ajustada: '.$field, $id);
        }

        return $rounded;
    }

    public function integer(mixed $value, int $min, int $max, string $id, string $field): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value) || ! is_finite((float) $value) || floor((float) $value) !== (float) $value || (float) $value < $min || (float) $value > $max) {
            $this->report->issue('entero inválido: '.$field, $id, true);

            return null;
        }

        return (int) $value;
    }

    public function boundedInteger(mixed $value, int $min, int $max, string $id, string $issue): ?int
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || floor((float) $value) !== (float) $value) {
            $this->report->issue('entero inválido: '.$issue, $id, true);

            return null;
        }
        $bounded = (int) max($min, min($max, (float) $value));
        if ((float) $value !== (float) $bounded) {
            $this->report->issue($issue, $id);
        }

        return $bounded;
    }

    public function weight(mixed $value, float $min, float $max, string $id): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0) {
            $this->report->issue('peso inválido', $id, true);

            return null;
        }

        return $this->number(round((float) $value * ($this->report->weightUnit === 'lb' ? 0.45359237 : 1), 2, PHP_ROUND_HALF_UP), $min, $max, 2, $id, 'peso');
    }

    public function text(mixed $value, int $max, string $id, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || str_contains($value, "\0")) {
            $this->report->issue('texto inválido: '.$field, $id, true);

            return null;
        }
        if (mb_strlen($value) > $max) {
            $this->report->issue('texto recortado: '.$field, $id, true);
            $value = mb_substr($value, 0, $max);
        }

        return $value;
    }

    /** @return list<array<string, mixed>> */
    public function rows(mixed $value, int $limit, string $id, string $field): array
    {
        if ($value === null) {
            return [];
        }
        if (! is_array($value) || ! array_is_list($value)) {
            $this->report->issue('lista inválida: '.$field, $id, true);

            return [];
        }
        $rows = [];
        foreach ($value as $row) {
            if (! is_array($row)) {
                $this->report->issue('elemento inválido: '.$field, $id, true);
            } elseif (count($rows) >= $limit) {
                $this->report->issue('límite: '.$field, $id, true);
            } else {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function localInstant(string $day, string $time, string $id): ?Carbon
    {
        $wall = Carbon::parse($day.' '.$time.':00', 'UTC')->getTimestamp();
        $zone = new DateTimeZone($this->timezone);
        $transitions = $zone->getTransitions($wall - 172800, $wall + 172800);
        $offsets = $transitions === [] ? [$zone->getOffset(Carbon::createFromTimestampUTC($wall))] : array_unique(array_column($transitions, 'offset'));
        $candidates = [];
        foreach ($offsets as $offset) {
            $candidate = Carbon::createFromTimestampUTC($wall - $offset)->startOfSecond();
            if ($candidate->copy()->setTimezone($this->timezone)->format('Y-m-d H:i') === $day.' '.$time) {
                $candidates[] = $candidate;
            }
        }
        if (count($candidates) !== 1) {
            $this->report->issue($candidates === [] ? 'hora local inexistente' : 'hora local ambigua', $id, true);

            return null;
        }

        return $candidates[0];
    }
}
