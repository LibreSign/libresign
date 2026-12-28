<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Tests\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[Group('DB')]
final class DirectSignControllerTest extends ApiTestCase {
	#[RunInSeparateProcess]
	public function testAccountNotAllowedToRequestSignaturesGetsTheDocumentedActionErrorBody(): void {
		$this->createAccount('not-a-requester', 'password');
		$this->getMockAppConfig()->setValueString(Application::APP_ID, 'groups_request_sign', '{"allowGroups":["admin"],"denyGroups":[]}');

		$this->request
			->withMethod('POST')
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('not-a-requester:password'),
				'OCS-APIRequest' => 'true',
				'Content-Type' => 'application/json',
			])
			->withRequestBody([
				'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
				'name' => 'document.pdf',
			])
			->withPath('/api/v1/sign/direct')
			->expectStatus(422);

		// assertRequest() also validates the body against the 422 schema.
		$data = json_decode($this->assertRequest()->getBody()->getContents(), true)['ocs']['data'];

		$this->assertSame(JSActions::ACTION_DO_NOTHING, $data['action']);
		$this->assertSame('You are not allowed to create signature requests', $data['errors'][0]['message']);
		$this->assertArrayNotHasKey('message', $data);
	}
}
