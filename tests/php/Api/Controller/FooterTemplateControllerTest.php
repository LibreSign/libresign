<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicyValue;
use OCA\Libresign\Tests\Api\ApiTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[Group('DB')]
final class FooterTemplateControllerTest extends ApiTestCase {
	#[RunInSeparateProcess]
	public function testGetFooterTemplateReturnsTextAndNumericExamples(): void {
		$this->createAccount('username', 'password');
		$appConfig = $this->getMockAppConfig();
		$appConfig->setValueString(Application::APP_ID, 'add_footer', FooterPolicyValue::encode(['enabled' => true]));
		$appConfig->setValueString(Application::APP_ID, 'add_footer.allow_child_override', '1');
		$this->request
			->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode('username:password'),
				'OCS-APIRequest' => 'true',
			])
			->withPath('/api/v1/footer-template');

		$body = json_decode($this->assertRequest()->getBody()->getContents(), true);
		$variables = $body['ocs']['data']['template_variables'];

		$this->assertIsInt($variables['qrcodeSize']['example']);
		$this->assertIsString($variables['signedBy']['example']);
	}
}
