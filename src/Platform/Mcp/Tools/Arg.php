<?php

namespace Platform\Mcp\Tools;

use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** Atajos para describir los argumentos de una ApiTool. */
final class Arg
{
    /** @return Closure(JsonSchema): Type */
    public static function string(string $description, bool $required = false, ?array $enum = null): Closure
    {
        return function (JsonSchema $schema) use ($description, $required, $enum): Type {
            $type = $schema->string()->description($description)->required($required);

            return $enum === null ? $type : $type->enum($enum);
        };
    }

    /** @return Closure(JsonSchema): Type */
    public static function uuid(string $description, bool $required = false): Closure
    {
        return self::string($description.' (UUID).', $required);
    }

    /** @return Closure(JsonSchema): Type */
    public static function date(string $description, bool $required = false): Closure
    {
        return self::string($description.' (AAAA-MM-DD).', $required);
    }

    /** @return Closure(JsonSchema): Type */
    public static function integer(string $description, bool $required = false): Closure
    {
        return fn (JsonSchema $schema): Type => $schema->integer()->description($description)->required($required);
    }

    /** @return Closure(JsonSchema): Type */
    public static function number(string $description, bool $required = false): Closure
    {
        return fn (JsonSchema $schema): Type => $schema->number()->description($description)->required($required);
    }

    /** @return Closure(JsonSchema): Type */
    public static function boolean(string $description, bool $required = false): Closure
    {
        return fn (JsonSchema $schema): Type => $schema->boolean()->description($description)->required($required);
    }

    /** Lista de objetos o valores con forma descrita en el texto; la valida el endpoint. @return Closure(JsonSchema): Type */
    public static function list(string $description, bool $required = false): Closure
    {
        return fn (JsonSchema $schema): Type => $schema->array()->description($description)->required($required);
    }

    /** Objeto con forma descrita en el texto; lo valida el endpoint. @return Closure(JsonSchema): Type */
    public static function object(string $description, bool $required = false): Closure
    {
        return fn (JsonSchema $schema): Type => $schema->object()->description($description)->required($required);
    }

    /** @return array<string, Closure(JsonSchema): Type> */
    public static function page(): array
    {
        return ['page' => self::integer('Página, desde 1.'), 'per_page' => self::integer('Resultados por página.')];
    }
}
