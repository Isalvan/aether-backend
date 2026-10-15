<?php

namespace Zenith\Planning\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'ZenithPlanWeek', type: 'object', required: ['0', '1', '2', '3', '4', '5', '6'], properties: [
    new OA\Property(property: '0', ref: '#/components/schemas/ZenithPlanRoutine', nullable: true),
    new OA\Property(property: '1', ref: '#/components/schemas/ZenithPlanRoutine', nullable: true),
    new OA\Property(property: '2', ref: '#/components/schemas/ZenithPlanRoutine', nullable: true),
    new OA\Property(property: '3', ref: '#/components/schemas/ZenithPlanRoutine', nullable: true),
    new OA\Property(property: '4', ref: '#/components/schemas/ZenithPlanRoutine', nullable: true),
    new OA\Property(property: '5', ref: '#/components/schemas/ZenithPlanRoutine', nullable: true),
    new OA\Property(property: '6', ref: '#/components/schemas/ZenithPlanRoutine', nullable: true),
])]
class PlanWeekSchema {}
