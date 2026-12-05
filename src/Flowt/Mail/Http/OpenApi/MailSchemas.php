<?php

namespace Flowt\Mail\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FlowtMailSettings', type: 'object',
    required: ['has_gemini_api_key', 'model', 'senders', 'retention_days', 'confidence_threshold', 'enabled'],
    properties: [
        new OA\Property(property: 'has_gemini_api_key', type: 'boolean'),
        new OA\Property(property: 'model', type: 'string', default: 'gemini-3.5-flash-lite'),
        new OA\Property(property: 'senders', type: 'array', items: new OA\Items(type: 'string', format: 'email')),
        new OA\Property(property: 'retention_days', type: 'integer', default: 90),
        new OA\Property(property: 'confidence_threshold', type: 'integer', default: 90),
        new OA\Property(property: 'enabled', type: 'boolean', default: false),
    ],
)]
#[OA\Schema(
    schema: 'FlowtMailSettingsData', type: 'object', required: ['data'],
    properties: [new OA\Property(property: 'data', ref: '#/components/schemas/FlowtMailSettings')],
)]
#[OA\Schema(
    schema: 'FlowtMailSettingsResponse', type: 'object', required: ['data', 'connection'],
    properties: [
        new OA\Property(property: 'data', ref: '#/components/schemas/FlowtMailSettings'),
        new OA\Property(property: 'connection', type: 'object', nullable: true, properties: [
            new OA\Property(property: 'gmail_account', type: 'string', format: 'email'),
            new OA\Property(property: 'status', type: 'string', enum: ['active', 'disconnected']),
            new OA\Property(property: 'read_from_at', type: 'string', format: 'date-time', nullable: true),
            new OA\Property(property: 'last_read_at', type: 'string', format: 'date-time', nullable: true),
        ]),
    ],
)]
#[OA\Schema(
    schema: 'FlowtMailSettingsInput', type: 'object', additionalProperties: false, minProperties: 1,
    properties: [
        new OA\Property(property: 'gemini_api_key', type: 'string', nullable: true, writeOnly: true, minLength: 1, maxLength: 500, description: 'Omitir conserva la clave; null la borra. Sin espacios.'),
        new OA\Property(property: 'model', type: 'string', maxLength: 100, pattern: '^gemini-[a-zA-Z0-9._-]+$', default: 'gemini-3.5-flash-lite'),
        new OA\Property(property: 'senders', type: 'array', maxItems: 100, items: new OA\Items(type: 'string', format: 'email', maxLength: 254), description: 'Direcciones exactas, distintas sin distinguir mayúsculas; [] desactiva la búsqueda'),
        new OA\Property(property: 'retention_days', type: 'integer', minimum: 1, maximum: 3650, default: 90),
        new OA\Property(property: 'confidence_threshold', type: 'integer', minimum: 0, maximum: 100, default: 90, description: 'Se exige además confianza alta (90) para contabilizar automáticamente'),
        new OA\Property(property: 'enabled', type: 'boolean', default: false),
    ],
)]
#[OA\Schema(
    schema: 'FlowtMailExtractedMovement', type: 'object',
    properties: [
        new OA\Property(property: 'kind', type: 'string', enum: ['income', 'expense']),
        new OA\Property(property: 'amount', type: 'string', description: 'Decimal exacto en unidades mayores, con punto y dos decimales'),
        new OA\Property(property: 'currency', type: 'string', enum: ['EUR']),
        new OA\Property(property: 'date', type: 'string', description: 'ISO 8601: AAAA-MM-DD o, si el correo indica la hora, AAAA-MM-DDTHH:MM:SS con desfase UTC'),
        new OA\Property(property: 'description', type: 'string', maxLength: 100),
        new OA\Property(property: 'confidence', type: 'integer', minimum: 0, maximum: 100),
        new OA\Property(property: 'category_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'cash_withdrawal', type: 'boolean', description: 'Reintegro en cajero: se contabiliza como transferencia de la cartera de la cuenta a la de Efectivo'),
    ],
)]
#[OA\Schema(
    schema: 'FlowtBankEmail', type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'gmail_account', type: 'string', format: 'email', nullable: true),
        new OA\Property(property: 'gmail_message_id', type: 'string'),
        new OA\Property(property: 'gmail_thread_id', type: 'string', nullable: true),
        new OA\Property(property: 'gmail_url', type: 'string', format: 'uri'),
        new OA\Property(property: 'sender', type: 'string'), new OA\Property(property: 'subject', type: 'string'),
        new OA\Property(property: 'received_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'status', type: 'string', enum: ['pending', 'processing', 'processed', 'failed', 'needs_review', 'discarded']),
        new OA\Property(property: 'error_reason', type: 'string', nullable: true),
        new OA\Property(property: 'attempts', type: 'integer'),
        new OA\Property(property: 'transaction_ids', type: 'array', items: new OA\Items(type: 'string', format: 'uuid')),
        new OA\Property(property: 'processed_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'), new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
    ],
)]
#[OA\Schema(
    schema: 'FlowtBankEmailDetail', type: 'object',
    allOf: [new OA\Schema(ref: '#/components/schemas/FlowtBankEmail'), new OA\Schema(properties: [
        new OA\Property(property: 'body', type: 'string', nullable: true, description: 'Texto para revisión; null tras la retención'),
        new OA\Property(property: 'authenticated', type: 'boolean'),
        new OA\Property(property: 'extracted_movements', type: 'array', nullable: true, items: new OA\Items(ref: '#/components/schemas/FlowtMailExtractedMovement')),
    ])],
)]
#[OA\Schema(
    schema: 'FlowtBankEmailResponse', type: 'object', required: ['data'],
    properties: [new OA\Property(property: 'data', ref: '#/components/schemas/FlowtBankEmailDetail')],
)]
#[OA\Schema(
    schema: 'FlowtMailApprovalInput', type: 'object', required: ['movements'],
    properties: [new OA\Property(property: 'movements', type: 'array', minItems: 1, maxItems: 20, items: new OA\Items(
        type: 'object', additionalProperties: false, required: ['kind', 'concept', 'amount_minor', 'currency', 'occurred_at'],
        properties: [
            new OA\Property(property: 'kind', type: 'string', enum: ['income', 'expense']),
            new OA\Property(property: 'concept', type: 'string', minLength: 1, maxLength: 100),
            new OA\Property(property: 'amount_minor', type: 'integer', minimum: 1, maximum: 9999999, description: 'Número JSON entero estricto; no admite cadenas ni floats'),
            new OA\Property(property: 'currency', type: 'string', enum: ['EUR']),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date-time', description: 'ISO 8601 con zona; desde 1900 y como máximo un día futuro'),
            new OA\Property(property: 'wallet_id', type: 'string', format: 'uuid', nullable: true),
            new OA\Property(property: 'category_id', type: 'string', format: 'uuid', nullable: true),
            new OA\Property(property: 'cash_withdrawal', type: 'boolean', default: false, description: 'Reintegro en cajero: exige kind expense; pasa el importe de la cartera indicada (o la principal) a la de Efectivo, que se crea si no existe'),
        ],
    ))],
)]
class MailSchemas {}
