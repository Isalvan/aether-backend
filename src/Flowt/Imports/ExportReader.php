<?php

namespace Flowt\Imports;

use InvalidArgumentException;
use JsonException;
use stdClass;

class ExportReader
{
    public function read(string $file): array
    {
        $resolved = realpath($file);
        if ($resolved === false || ! is_file($resolved) || ! is_readable($resolved)) {
            throw new InvalidArgumentException('El fichero de exportación no existe o no se puede leer.');
        }
        $contents = file_get_contents($resolved);
        if ($contents === false) {
            throw new InvalidArgumentException('No se puede leer la exportación.');
        }
        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            $objects = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('La exportación no contiene JSON válido.');
        }
        if (! $objects instanceof stdClass || ! ($objects->collections ?? null) instanceof stdClass
            || ! is_array($data) || ($data['format'] ?? null) !== 'flowt-firestore-export' || ($data['version'] ?? null) !== 1
            || ! is_string($data['owner_uid'] ?? null) || $data['owner_uid'] === '' || ! is_array($data['collections'] ?? null)) {
            throw new InvalidArgumentException('Formato, versión o propietario de exportación inválidos.');
        }
        try {
            SourceValue::date($data['exported_at'] ?? null);
        } catch (ImportSkipped) {
            throw new InvalidArgumentException('La exportación necesita exported_at válido en UTC.');
        }
        foreach (['huchas', 'movimientos', 'suscripciones', 'categorias', 'bancos'] as $collection) {
            $documents = $data['collections'][$collection] ?? null;
            if (! is_array($documents) || ! array_is_list($documents) || ! is_array($objects->collections->{$collection} ?? null)) {
                throw new InvalidArgumentException("La colección {$collection} debe ser una lista.");
            }
            $ids = [];
            foreach ($documents as $document) {
                if (! is_array($document) || ! is_string($document['id'] ?? null) || $document['id'] === ''
                    || strlen($document['id']) > 512 || isset($ids[$document['id']])) {
                    throw new InvalidArgumentException("La colección {$collection} contiene un documento sin id válido o un id repetido.");
                }
                $ids[$document['id']] = true;
            }
        }
        if (! ($objects->collections->settings ?? null) instanceof stdClass) {
            throw new InvalidArgumentException('settings debe ser un objeto.');
        }
        if (property_exists($objects->collections, 'review_configuration') && ! $objects->collections->review_configuration instanceof stdClass) {
            throw new InvalidArgumentException('review_configuration debe ser un objeto.');
        }

        return $data;
    }
}
