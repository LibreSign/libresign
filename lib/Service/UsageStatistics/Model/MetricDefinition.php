<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\UsageStatistics\Model;

final readonly class MetricDefinition {
	public const string KIND_SNAPSHOT = 'snapshot';
	public const string KIND_PERIOD = 'period';

	public function __construct(
		public string $category,
		public string $key,
		public string $type,
		public string $kind,
		public string $aggregation,
		public string $description,
		public bool $required,
	) {
	}

	public function id(): string {
		return $this->category . '.' . $this->key;
	}

	public function isSnapshot(): bool {
		return $this->kind === self::KIND_SNAPSHOT;
	}
}
