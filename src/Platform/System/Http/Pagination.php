<?php

namespace Platform\System\Http;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'PaginationMeta',
    title: 'Metadatos de paginación',
    type: 'object',
    required: ['current_page', 'per_page', 'total', 'last_page'],
    properties: [
        new OA\Property(property: 'current_page', type: 'integer', example: 1),
        new OA\Property(property: 'per_page', type: 'integer', example: 25),
        new OA\Property(property: 'total', type: 'integer', example: 42),
        new OA\Property(property: 'last_page', type: 'integer', example: 2),
    ]
)]
class Pagination
{
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    /**
     * Regla de validación común para el parámetro per_page de los listados.
     *
     * @return list<string>
     */
    public static function perPageRules(): array
    {
        return ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE];
    }

    public static function perPage(Request $request): int
    {
        return $request->integer('per_page', self::DEFAULT_PER_PAGE);
    }

    /**
     * Forma común del bloque meta de los listados: {data: [...], meta: {...}}.
     *
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     * @return array{current_page: int, per_page: int, total: int, last_page: int}
     */
    public static function meta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ];
    }
}
