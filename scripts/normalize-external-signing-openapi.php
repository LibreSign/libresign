<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Nextcloud's extractor produces a nullable allOf reference without a type.
 * In OpenAPI 3.0, that does not permit null. Expand the referenced object
 * for nullable CSC results and close the fixed-shape signer responses.
 * Document the redacted email identity representation and leave intentionally
 * open configuration maps intact.
 */
function normalizeExternalSigningSchema(stdClass $schema, stdClass $schemas): void {
	if (($schema->nullable ?? false) && isset($schema->allOf) && count($schema->allOf) === 1) {
		$ref = $schema->allOf[0]->{'$ref'} ?? '';
		$name = basename($ref);
		if (str_starts_with($ref, '#/components/schemas/ExternalSigning') && isset($schemas->$name)) {
			$referenced = $schemas->$name;
			if (($referenced->type ?? null) !== 'object' || !isset($referenced->properties)) {
				throw new RuntimeException('Expected a fixed CSC response object: ' . $name);
			}
			unset($schema->allOf);
			foreach (get_object_vars($referenced) as $key => $value) {
				$schema->$key = $value;
			}
		}
	}
	if (($schema->type ?? null) === 'object' && isset($schema->properties) && !isset($schema->additionalProperties)) {
		$schema->additionalProperties = false;
	}
	foreach (get_object_vars($schema) as $key => $value) {
		if ($key === 'properties' && $value instanceof stdClass) {
			foreach (get_object_vars($value) as $property) {
				normalizeExternalSigningSchema($property, $schemas);
			}
		} elseif ($key === 'items' && $value instanceof stdClass) {
			normalizeExternalSigningSchema($value, $schemas);
		}
	}
}

foreach (['openapi.json', 'openapi-administration.json', 'openapi-full.json'] as $file) {
	$path = dirname(__DIR__) . '/' . $file;
	$document = json_decode((string)file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
	$schemas = $document->components->schemas;
	if (isset($schemas->IdentifyMethod->properties->value)) {
		$schemas->IdentifyMethod->properties->value->description = 'Identity value; empty when an email identity is redacted for public signing. Masked display and matching data are returned separately.';
	}
	foreach (['AvailabilityResponse', 'ContinueResponse', 'Credential', 'Publication', 'Session', 'SessionResponse'] as $suffix) {
		$name = 'ExternalSigning' . $suffix;
		if (isset($schemas->$name)) {
			normalizeExternalSigningSchema($schemas->$name, $schemas);
		}
	}
	file_put_contents($path, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
}
