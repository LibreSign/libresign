<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\OpenApi;

use RuntimeException;

/**
 * Reads committed OpenAPI specifications and reports functional-tag violations.
 *
 * This helper does not boot Nextcloud or open a database connection.
 */
final class OpenApiFunctionalTags {
	public const array APPROVED_TAGS = [
		'appearance',
		'certificates',
		'documents',
		'identity',
		'notifications',
		'policies',
		'requests',
		'signing',
		'system',
		'verification',
	];

	private const array HTTP_METHODS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace'];

	/**
	 * @return list<array{operationId: string, method: string, path: string, tags: list<string>, raw: array<string, mixed>}>
	 */
	public static function loadOperations(string $path): array {
		if (!is_file($path)) {
			throw new RuntimeException("Missing specification: {$path}");
		}

		$decoded = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($decoded) || !isset($decoded['paths']) || !is_array($decoded['paths'])) {
			throw new RuntimeException("Specification has no paths object: {$path}");
		}

		$operations = [];
		foreach ($decoded['paths'] as $route => $methods) {
			if (!is_array($methods)) {
				continue;
			}
			foreach ($methods as $method => $operation) {
				if (!in_array(strtolower((string)$method), self::HTTP_METHODS, true) || !is_array($operation)) {
					continue;
				}
				if (!isset($operation['operationId']) || !is_string($operation['operationId'])) {
					throw new RuntimeException("Unclassified operation without operationId: {$method} {$route} in {$path}");
				}
				$tags = $operation['tags'] ?? [];
				if (!is_array($tags)) {
					throw new RuntimeException("Invalid tags for {$operation['operationId']} in {$path}");
				}
				$operations[] = [
					'operationId' => $operation['operationId'],
					'method' => strtoupper((string)$method),
					'path' => (string)$route,
					'tags' => array_values(array_map(static fn (mixed $tag): string => (string)$tag, $tags)),
					'raw' => $operation,
				];
			}
		}

		return $operations;
	}

	/**
	 * @param array<string, mixed> $operation
	 */
	public static function routeKey(array $operation): string {
		return $operation['method'] . ' ' . $operation['path'];
	}

	/**
	 * @param list<array{operationId: string, method: string, path: string, tags: list<string>, raw?: array<string, mixed>}> $operations
	 * @return array{
	 *   errors: list<string>,
	 *   byId: array<string, array{operationId: string, method: string, path: string, tags: list<string>, raw?: array<string, mixed>}>,
	 *   byRoute: array<string, array{operationId: string, method: string, path: string, tags: list<string>, raw?: array<string, mixed>}>
	 * }
	 */
	public static function indexOperations(string $label, array $operations): array {
		$errors = [];
		$byId = [];
		$byRoute = [];

		foreach ($operations as $operation) {
			$id = $operation['operationId'];
			$route = self::routeKey($operation);

			if (isset($byId[$id])) {
				$previous = $byId[$id];
				$errors[] = "Duplicate operationId {$id} in {$label}: "
					. self::routeKey($previous) . " and {$route}";
			} else {
				$byId[$id] = $operation;
			}

			if (isset($byRoute[$route])) {
				$previous = $byRoute[$route];
				$errors[] = "Duplicate {$route} in {$label}: {$previous['operationId']} and {$id}";
			} else {
				$byRoute[$route] = $operation;
			}
		}

		return [
			'errors' => $errors,
			'byId' => $byId,
			'byRoute' => $byRoute,
		];
	}

	/**
	 * @param list<array{operationId: string, method: string, path: string, tags: list<string>, raw?: array<string, mixed>}> $operations
	 * @return list<string>
	 */
	public static function collectErrors(string $label, array $operations): array {
		$indexed = self::indexOperations($label, $operations);
		$errors = $indexed['errors'];

		foreach ($operations as $operation) {
			$id = $operation['operationId'];
			$location = "{$label} " . self::routeKey($operation) . " ({$id})";

			if (count($operation['tags']) !== 1) {
				$errors[] = "{$location} must have exactly one functional tag, got: "
					. json_encode($operation['tags']);
				continue;
			}

			$tag = $operation['tags'][0];
			if (!in_array($tag, self::APPROVED_TAGS, true)) {
				$errors[] = "{$location} uses unapproved tag '{$tag}'";
			}
		}

		return $errors;
	}

	/**
	 * @param array{
	 *   byId: array<string, array{operationId: string, method: string, path: string, tags: list<string>, raw?: array<string, mixed>}>,
	 *   byRoute: array<string, array{operationId: string, method: string, path: string, tags: list<string>, raw?: array<string, mixed>}>
	 * } $default
	 * @param array{
	 *   byId: array<string, array{operationId: string, method: string, path: string, tags: list<string>, raw?: array<string, mixed>}>,
	 *   byRoute: array<string, array{operationId: string, method: string, path: string, tags: list<string>, raw?: array<string, mixed>}>
	 * } $administration
	 * @return list<string>
	 */
	public static function collectScopeOverlapErrors(array $default, array $administration): array {
		$errors = [];
		foreach (array_intersect_key($default['byId'], $administration['byId']) as $id => $operation) {
			$errors[] = 'openapi.json and openapi-administration.json share operationId '
				. $id . ' (' . self::routeKey($operation) . ')';
		}
		foreach (array_intersect_key($default['byRoute'], $administration['byRoute']) as $route => $operation) {
			$errors[] = 'openapi.json and openapi-administration.json share '
				. $route . ' (' . $operation['operationId'] . ')';
		}
		return $errors;
	}

	/**
	 * @param list<string> $unionIds
	 * @param list<string> $fullIds
	 * @param list<string> $unionRoutes
	 * @param list<string> $fullRoutes
	 * @return list<string>
	 */
	public static function collectFullSpecConsistencyErrors(
		array $unionIds,
		array $fullIds,
		array $unionRoutes = [],
		array $fullRoutes = [],
	): array {
		$errors = [];

		$extraInFull = array_values(array_diff($fullIds, $unionIds));
		$missingFromFull = array_values(array_diff($unionIds, $fullIds));
		if ($extraInFull !== []) {
			$errors[] = 'openapi-full.json contains operations missing from the scoped specs: '
				. implode(', ', $extraInFull);
		}
		if ($missingFromFull !== []) {
			$errors[] = 'openapi-full.json is missing operations from the scoped specs: '
				. implode(', ', $missingFromFull);
		}

		$extraRoutesInFull = array_values(array_diff($fullRoutes, $unionRoutes));
		$missingRoutesFromFull = array_values(array_diff($unionRoutes, $fullRoutes));
		if ($extraRoutesInFull !== []) {
			$errors[] = 'openapi-full.json contains routes missing from the scoped specs: '
				. implode(', ', $extraRoutesInFull);
		}
		if ($missingRoutesFromFull !== []) {
			$errors[] = 'openapi-full.json is missing routes from the scoped specs: '
				. implode(', ', $missingRoutesFromFull);
		}

		return $errors;
	}
}
