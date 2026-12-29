<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\CsvParticipantParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvParticipantParserTest extends TestCase {

	public function testDuplicateEmailsMarkEveryConflictingRecord(): void {
		$rows = (new CsvParticipantParser())->parse("email\nOne@example.test\none@example.test\n");
		$this->assertSame(['Duplicate participant email'], $rows[0]['errors']);
		$this->assertSame(['Duplicate participant email'], $rows[1]['errors']);
	}

	public function testDoesNotSilentlyDefaultUnsupportedRoleZero(): void {
		$rows = (new CsvParticipantParser())->parse("email,role\na@example.test,0\n");
		$this->assertSame('0', $rows[0]['signer']['participantRole']);
	}

	#[DataProvider('invalidCsv')]
	public function testRejectsUnsupportedOrMalformedInput(string $csv): void {
		$this->expectException(LibresignException::class);
		(new CsvParticipantParser())->parse($csv);
	}

	public static function invalidCsv(): array {
		return [
			'missing email' => ["name\nPerson\n"],
			'unknown header' => ["email,phone\na@example.test,123\n"],
			'duplicate header' => ["email,email\na@example.test,b@example.test\n"],
			'wrong field count' => ["email,name\na@example.test\n"],
			'unterminated quote' => ["email,name\na@example.test,\"Person\n"],
			'quote inside unquoted field' => ["email,name\na@example.test,Per\"son\n"],
			'characters after quote' => ["email,name\na@example.test,\"Person\"bad\n"],
			'invalid utf8' => ["email,name\na@example.test,\xff\n"],
			'too large' => [str_repeat('x', 1048577)],
			'too many records' => ["email\n" . str_repeat("a@example.test\n", 501)],
			'empty input' => [''],
		];
	}

	public function testSupportsBomQuotedCommasQuotesAndMultilineRecords(): void {
		$rows = (new CsvParticipantParser())->parse("\xef\xbb\xbfemail,name\r\na@example.test,\"Person, \"\"One\"\"\nSecond line\"\r\n");
		$this->assertCount(1, $rows);
		$this->assertSame("Person, \"One\"\nSecond line", $rows[0]['signer']['displayName']);
		$this->assertSame('signer', $rows[0]['signer']['participantRole']);
	}
}
