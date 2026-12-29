<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Api\Controller;

use ByJG\ApiTools\Base\Schema;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Service\Envelope\EnvelopeService;
use OCA\Libresign\Tests\Api\ApiTestCase;
use OCP\ISession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * The validation of a document is public by default, so it must not tell
 * everyone from where and with which device each person signed.
 *
 * @internal
 */
#[Group('DB')]
final class SignerMetadataPrivacyApiTest extends ApiTestCase {
	private const string IP_ADDRESS = '203.0.113.7';
	private const string USER_AGENT = 'Signer browser';
	private const string LINK_HOLDER = 'link holder';
	private const string CITY = 'Signer city';

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('viewers')]
	public function testValidationShowsSignerMetadataAccordingToTheViewer(?string $viewer, bool $isEnvelope, array $visible): void {
		$owner = $this->createAccount('owner', 'password');
		$this->createAccount('stranger', 'password');
		$this->createAccount('signer', 'password')->setEMailAddress('signer@test.coop');

		$file = $this->requestSignFile([
			'file' => ['base64' => base64_encode(file_get_contents(__DIR__ . '/../../fixtures/pdfs/small_valid.pdf'))],
			'name' => 'document',
			'signers' => [[
				'identifyMethods' => [[
					'method' => 'email',
					'mandatory' => 0,
					'value' => 'signer@test.coop',
				]],
			]],
			'userManager' => $owner,
		]);
		$signRequest = $this->getSignersFromFileId($file->getId())[0];
		$signRequest->setMetadata([
			'remote-address' => self::IP_ADDRESS,
			'user-agent' => self::USER_AGENT,
			'geolocation' => [
				'ip' => ['status' => 'resolved', 'sourceIp' => self::IP_ADDRESS, 'city' => self::CITY],
			],
		]);
		\OCP\Server::get(SignRequestMapper::class)->update($signRequest);

		$target = $file;
		if ($isEnvelope) {
			$envelopes = \OCP\Server::get(EnvelopeService::class);
			$target = $envelopes->createEnvelope('envelope', $owner->getUID(), 1);
			$envelopes->addFileToEnvelope($target->getId(), $file);
		}

		$this->allowUndocumentedFieldsOfEnvelopes();
		$opensSigningLink = $viewer === self::LINK_HOLDER;
		$this->request->withPath('/api/v1/file/validate/uuid/'
			. ($opensSigningLink && !$isEnvelope ? $signRequest->getUuid() : $target->getUuid()));
		if ($opensSigningLink) {
			\OCP\Server::get(ISession::class)->set(
				'identify_method_id',
				\OCP\Server::get(IdentifyMethodMapper::class)->getIdentifyMethodsFromSignRequestId($signRequest->getId())[0]->getId(),
			);
		} elseif ($viewer !== null) {
			$this->request->withRequestHeader([
				'Authorization' => 'Basic ' . base64_encode($viewer . ':password'),
			]);
		}
		$body = $this->assertRequest()->getBody()->getContents();

		$this->assertStringContainsString('signer@test.coop', $body, 'The signer has to be in the response');
		$found = array_filter(
			[self::IP_ADDRESS, self::USER_AGENT, self::CITY],
			static fn (string $value): bool => str_contains($body, $value),
		);
		$this->assertSame($visible, array_values($found));
	}

	/** The contract does not list every field of the documents of an envelope, such as the metadata of the signer. */
	private function allowUndocumentedFieldsOfEnvelopes(): void {
		$data = $this->removeBasePath(json_decode(file_get_contents('openapi-full.json'), true));
		$data['servers'][] = ['url' => '/ocs/v2.php/ocsapp/apps/libresign'];
		$data['components']['schemas']['ValidateMetadata']['additionalProperties'] = true;
		$data['components']['schemas']['ValidatedChildFile']['additionalProperties'] = true;
		$data['components']['schemas']['ValidatedChildSigner']['additionalProperties'] = true;
		$this->setSchema(Schema::getInstance($data));
	}

	/** @return iterable<string, array{?string, bool, list<string>}> */
	public static function viewers(): iterable {
		foreach (['document' => false, 'envelope' => true] as $type => $isEnvelope) {
			yield "$type, anonymous" => [null, $isEnvelope, []];
			yield "$type, whoever has the signing link" => [self::LINK_HOLDER, $isEnvelope, []];
			yield "$type, another account" => ['stranger', $isEnvelope, []];
			yield "$type, requester" => ['owner', $isEnvelope, [self::CITY]];
			yield "$type, the signer" => ['signer', $isEnvelope, [self::IP_ADDRESS, self::USER_AGENT, self::CITY]];
		}
	}
}
