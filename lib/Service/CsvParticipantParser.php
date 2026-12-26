<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use OCA\Libresign\Exception\LibresignException;

final class CsvParticipantParser {
	/** @return list<array{record: int, signer: array{identifyMethods: list<array{method: string, value: string}>, displayName: string, participantRole: string}, errors: list<string>}> */
	public function parse(string $csv): array {
		if (strlen($csv) > 1048576 || !mb_check_encoding($csv, 'UTF-8')) {
			throw new LibresignException('CSV must be UTF-8 and at most 1 MiB');
		}
		if (str_starts_with($csv, "\xef\xbb\xbf")) {
			$csv = substr($csv, 3);
		}
		$this->validateSyntax($csv);
		$stream = fopen('php://temp', 'r+');
		if ($stream === false) {
			throw new LibresignException('Unable to read CSV');
		}
		try {
			fwrite($stream, $csv);
			rewind($stream);
			$headers = fgetcsv($stream, 0, ',', '"', '');
			if ($headers === false || !in_array('email', $headers, true)
				|| count(array_unique($headers)) !== count($headers)
				|| array_diff($headers, ['email', 'name', 'role']) !== []) {
				throw new LibresignException('CSV requires email and only supports email, name and role headers');
			}
			$rows = [];
			while (($fields = fgetcsv($stream, 0, ',', '"', '')) !== false) {
				if (count($rows) >= 500) {
					throw new LibresignException('CSV supports at most 500 data records');
				}
				if (count($fields) !== count($headers)) {
					throw new LibresignException('CSV field count does not match the header');
				}
				$data = array_combine($headers, $fields);
				$rows[] = [
					'record' => count($rows) + 1,
					'signer' => [
						'identifyMethods' => [['method' => 'email', 'value' => (string)$data['email']]],
						'displayName' => (string)($data['name'] ?? ''),
						'participantRole' => isset($data['role']) && $data['role'] !== '' ? $data['role'] : 'signer',
					],
					'errors' => [],
				];
			}
			if ($rows === []) {
				throw new LibresignException('CSV contains no data records');
			}
			$counts = array_count_values(array_map(static fn (array $row): string => strtolower($row['signer']['identifyMethods'][0]['value']), $rows));
			foreach ($rows as &$row) {
				if ($counts[strtolower($row['signer']['identifyMethods'][0]['value'])] > 1) {
					$row['errors'][] = 'Duplicate participant email';
				}
			}
			unset($row);
			return $rows;
		} finally {
			fclose($stream);
		}
	}
	/** Guard the permissive standard parser against malformed quote syntax. */
	private function validateSyntax(string $csv): void {
		$state = 'start';
		$length = strlen($csv);
		for ($i = 0; $i < $length; $i++) {
			$char = $csv[$i];
			if ($state === 'quoted') {
				if ($char === '"') {
					if ($i + 1 < $length && $csv[$i + 1] === '"') {
						$i++;
					} else {
						$state = 'closed';
					}
				}
				continue;
			}
			if ($char === ',' || $char === "\n" || $char === "\r") {
				if ($char === "\r" && ($csv[$i + 1] ?? '') !== "\n") {
					throw new LibresignException('CSV line endings must be LF or CRLF');
				}
				$state = 'start';
				continue;
			}
			if ($char === '"' && $state === 'start') {
				$state = 'quoted';
			} elseif ($char === '"' || $state === 'closed') {
				throw new LibresignException('Malformed CSV quoting');
			} else {
				$state = 'bare';
			}
		}
		if ($state === 'quoted') {
			throw new LibresignException('Unterminated CSV quoted field');
		}
	}
}
