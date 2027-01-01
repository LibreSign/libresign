<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use OCA\Libresign\Tests\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[Group('DB')]
final class IdentifyControllerTest extends ApiTestCase {
	public static function accountEmails(): array {
		return [
			'with email' => ['searched@test.coop'],
			'without email' => [''],
		];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('accountEmails')]
	public function testSearchReturnsTheAccount(string $email): void {
		$this->createAccount('searched', 'password')->setSystemEMailAddress($email);
		$this->createAccount('requester', 'password', 'admin');
		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('requester:password'),
				'OCS-APIRequest' => 'true',
			])
			->withPath('/api/v1/identify-account/search')
			->withQuery(['search' => 'searched']);

		$body = json_decode($this->assertRequest()->getBody()->getContents(), true);

		$this->assertSame('searched', $body['ocs']['data'][0]['identify']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testSearchingOwnAccountWithoutEmailReturnsEmptySubname(): void {
		$username = uniqid('adminwithoutemail');
		$this->createAccount($username, 'password', 'admin')->setSystemEMailAddress('');
		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode($username . ':password'),
				'OCS-APIRequest' => 'true',
			])
			->withPath('/api/v1/identify-account/search')
			->withQuery(['search' => $username]);

		$body = json_decode($this->assertRequest()->getBody()->getContents(), true);

		$this->assertSame($username, $body['ocs']['data'][0]['identify']);
		$this->assertSame('', $body['ocs']['data'][0]['subname']);
	}
}
