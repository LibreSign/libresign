<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\OpenApi;

use OCA\Libresign\Helper\JSActions;
use OCA\Libresign\Service\Identify\ResultFormatter;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\LegalInformation\LegalInformationPolicy;
use OCA\Libresign\Service\Policy\ValidationEffectivePolicyService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every property the contract declares as required must be sent.
 *
 * The bodies below are produced by the same classes the controllers use
 * (ResolvedPolicy::toArray(), ResultFormatter, the public validation
 * projection, the {action, errors} body of the signer middleware) and are
 * checked against the generated specification.
 */
final class OpenApiRequiredResponsePropertiesTest extends TestCase {
	private static ?array $spec = null;

	private static function spec(): array {
		if (self::$spec === null) {
			$content = file_get_contents(dirname(__DIR__, 4) . '/openapi-full.json');
			self::assertNotFalse($content);
			self::$spec = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
		}
		return self::$spec;
	}

	private static function responseData(string $operationId, int $status): array {
		foreach (self::spec()['paths'] as $path) {
			foreach ($path as $operation) {
				if (is_array($operation) && ($operation['operationId'] ?? null) === $operationId) {
					$schema = $operation['responses'][(string)$status]['content']['application/json']['schema'];
					// Several documented bodies for one status are an anyOf of whole OCS envelopes.
					$envelopes = $schema['anyOf'] ?? [$schema];
					$bodies = array_map(static fn (array $envelope): array => $envelope['properties']['ocs']['properties']['data'], $envelopes);
					return count($bodies) === 1 ? $bodies[0] : ['anyOf' => $bodies];
				}
			}
		}
		self::fail('Missing operation: ' . $operationId);
	}

	private static function component(string $name): array {
		return ['$ref' => '#/components/schemas/' . $name];
	}

	/**
	 * Errors found validating $data against $schema; empty when it conforms.
	 * Covers the keywords the generated specification uses. A PHP empty array
	 * is a JSON array, so it never satisfies an object schema.
	 *
	 * @return list<string>
	 */
	private static function errors(array $schema, mixed $data, string $path = ''): array {
		if (isset($schema['$ref'])) {
			$name = substr($schema['$ref'], strlen('#/components/schemas/'));
			return self::errors(self::spec()['components']['schemas'][$name], $data, $path);
		}
		if ($data === null && ($schema['nullable'] ?? false)) {
			return [];
		}
		// json_encode() writes a stdClass as {}, whereas an empty PHP array becomes [].
		$isJsonObject = $data instanceof \stdClass;
		if ($isJsonObject) {
			$data = (array)$data;
		}
		$errors = [];
		foreach ($schema['allOf'] ?? [] as $branch) {
			$errors = array_merge($errors, self::errors($branch, $data, $path));
		}
		foreach (['anyOf', 'oneOf'] as $keyword) {
			if (!isset($schema[$keyword])) {
				continue;
			}
			$matches = 0;
			$branchErrors = [];
			foreach ($schema[$keyword] as $branch) {
				$found = self::errors($branch, $data, $path);
				if ($found === []) {
					$matches++;
				}
				$branchErrors = array_merge($branchErrors, $found);
			}
			if ($matches === 0) {
				$errors = array_merge($errors, $branchErrors);
			} elseif ($keyword === 'oneOf' && $matches > 1) {
				$errors[] = $path . ' matches more than one oneOf branch';
			}
		}
		$type = $schema['type'] ?? null;
		if ($type !== null && !($isJsonObject && $type === 'object') && !self::matchesType($type, $data)) {
			return array_merge($errors, [$path . ' must be ' . $type]);
		}
		if (isset($schema['enum']) && !in_array($data, $schema['enum'], true)) {
			$errors[] = $path . ' is not one of the allowed values';
		}
		if (isset($schema['minimum']) && is_numeric($data) && $data < $schema['minimum']) {
			$errors[] = $path . ' is below the minimum';
		}
		if (is_array($data) && $type === 'array') {
			foreach ($data as $index => $item) {
				$errors = array_merge($errors, self::errors($schema['items'] ?? [], $item, $path . '/' . $index));
			}
		}
		if (is_array($data) && ($type === 'object' || isset($schema['required']) || isset($schema['properties']))) {
			$errors = array_merge($errors, self::objectErrors($schema, $data, $path));
		}
		return $errors;
	}

	/** @return list<string> */
	private static function objectErrors(array $schema, array $data, string $path): array {
		$errors = [];
		foreach ($schema['required'] ?? [] as $name) {
			if (!array_key_exists($name, $data)) {
				$errors[] = $path . ' is missing required property ' . $name;
			}
		}
		foreach ($data as $name => $value) {
			if (isset($schema['properties'][$name])) {
				$errors = array_merge($errors, self::errors($schema['properties'][$name], $value, $path . '/' . $name));
			} elseif (is_array($schema['additionalProperties'] ?? null)) {
				$errors = array_merge($errors, self::errors($schema['additionalProperties'], $value, $path . '/' . $name));
			} elseif (($schema['additionalProperties'] ?? true) === false) {
				$errors[] = $path . ' has unexpected property ' . $name;
			}
		}
		return $errors;
	}

	private static function matchesType(string $type, mixed $data): bool {
		return match ($type) {
			'object' => is_array($data) && !array_is_list($data),
			'array' => is_array($data) && array_is_list($data),
			'string' => is_string($data),
			'boolean' => is_bool($data),
			'integer' => is_int($data),
			'number' => is_int($data) || is_float($data),
			default => true,
		};
	}

	private static function assertConforms(array $schema, mixed $data): void {
		self::assertSame([], self::errors($schema, $data));
	}

	private static function resolvedPolicyState(): array {
		return (new ResolvedPolicy())
			->setPolicyKey('signature_flow')
			->setEffectiveValue('parallel')
			->setSourceScope('system')
			->setVisible(true)
			->toArray();
	}

	public static function policyWriteOperations(): array {
		return [
			'policy-set-system' => ['policy-set-system'],
			'policy-set-user-preference' => ['policy-set-user-preference'],
			'policy-clear-user-preference' => ['policy-clear-user-preference'],
		];
	}

	#[DataProvider('policyWriteOperations')]
	public function testPolicyWriteResponseDoesNotRequireRuleCounts(string $operationId): void {
		// The write controllers answer with ResolvedPolicy::toArray(), which has no rule counts.
		$body = ['message' => 'Settings saved', 'policy' => self::resolvedPolicyState()];

		self::assertConforms(self::responseData($operationId, 200), $body);
	}

	public function testCompoundPolicyWriteResponseDoesNotRequireRuleCounts(): void {
		$body = [
			'message' => 'Settings saved',
			'policies' => ['signature_flow' => self::resolvedPolicyState()],
		];

		self::assertConforms(self::responseData('policy-set-system-compound', 200), $body);
	}

	public function testEffectivePoliciesStillRequireRuleCounts(): void {
		// policy-effective always adds the counts, so the contract keeps them required there.
		$withoutCounts = ['policies' => ['signature_flow' => self::resolvedPolicyState()]];
		$withCounts = ['policies' => ['signature_flow' => self::resolvedPolicyState() + [
			'groupCount' => 0,
			'userCount' => 0,
			'everyoneCount' => 0,
		]]];

		$schema = self::responseData('policy-effective', 200);
		self::assertNotSame([], self::errors($schema, $withoutCounts));
		self::assertConforms($schema, $withCounts);
		foreach (['groupCount', 'userCount', 'everyoneCount'] as $count) {
			$withoutOne = $withCounts;
			unset($withoutOne['policies']['signature_flow'][$count]);
			self::assertNotSame([], self::errors($schema, $withoutOne), $count . ' must stay required');
		}
	}

	public static function publicValidationOperations(): array {
		return [
			'validate by uuid' => ['file-validate-uuid'],
			'validate by file id' => ['file-validate-file-id'],
			'validate binary' => ['file-validate-binary'],
		];
	}

	#[DataProvider('publicValidationOperations')]
	public function testPublicValidationPoliciesDocumentOnlyWhatIsExposed(string $operationId): void {
		$policyService = new class extends PolicyService {
			public function __construct() {
			}

			public function resolveKnownPolicyStates(array $requestOverrides = [], ?array $activeContext = null): array {
				return [
					LegalInformationPolicy::KEY => [
						'policyKey' => LegalInformationPolicy::KEY,
						'effectiveValue' => 'Legal text',
						'sourceScope' => 'group',
						'visible' => true,
						'editableByCurrentActor' => false,
						'allowedValues' => [],
						'canSaveAsUserDefault' => false,
						'canUseAsRequestOverride' => false,
						'preferenceWasCleared' => false,
						'blockedBy' => null,
						'groupCount' => 1,
						'userCount' => 2,
						'everyoneCount' => 3,
					],
				];
			}
		};
		$policies = (new ValidationEffectivePolicyService($policyService))->getPublicValidationEffectivePolicies([]);

		// The projection must keep hiding scope and rule counts from the public page.
		self::assertSame(
			['policyKey' => LegalInformationPolicy::KEY, 'effectiveValue' => 'Legal text'],
			$policies['policies'][LegalInformationPolicy::KEY],
		);
		$schema = self::spec()['components']['schemas']['ValidatedFileResponse'];
		$property = null;
		foreach ($schema['allOf'] as $branch) {
			$property ??= $branch['properties']['effective_policies'] ?? null;
		}
		self::assertNotNull($property);
		self::assertConforms($property, $policies);
		self::assertSame(self::component('ValidatedFileResponse'), self::responseData($operationId, 200));
	}

	public function testIdentifySearchItemDoesNotRequireShareType(): void {
		$formatter = new ResultFormatter();
		$list = $formatter->formatForNcSelect([
			['label' => 'Alice', 'shareWithDisplayNameUnique' => 'alice', 'value' => ['shareType' => 0, 'shareWith' => 'alice']],
		]);
		$list = array_values($formatter->replaceShareTypeWithMethod($list));

		self::assertArrayNotHasKey('shareType', $list[0]);
		self::assertConforms(self::responseData('identify-search', 200), $list);
	}

	public static function signerMiddlewareOperations(): array {
		return [
			'reject by signer uuid' => ['sign_file-reject-by-signer-uuid'],
			'request code by file id' => ['sign_file-request-code-by-file-id'],
			'request code by signer uuid' => ['sign_file-request-code-by-signer-uuid'],
		];
	}

	#[DataProvider('signerMiddlewareOperations')]
	public function testSignerMiddlewareRejectionBodyIsDocumentedAt422(string $operationId): void {
		// #[RequireSigner] rejects with the {action, errors} body of SignerValidator::throwSignerActionError().
		$middlewareBody = [
			'action' => JSActions::ACTION_DO_NOTHING,
			'errors' => [['message' => 'Invalid UUID']],
		];
		$controllerBody = ['message' => 'Unable to send verification code.'];
		$renewPromptBody = [
			'action' => JSActions::ACTION_RENEW_EMAIL,
			'title' => 'Link expired',
			'body' => 'The link to sign the document has expired.',
			'uuid' => '11111111-1111-4111-8111-111111111111',
			'renewButton' => 'Renew',
		];
		$loginRequiredBody = [
			'action' => JSActions::ACTION_REDIRECT,
			'errors' => ['You are not logged in. Please log in.'],
			'redirect' => '/login?redirect_url=/apps/libresign/p/sign/11111111-1111-4111-8111-111111111111',
		];

		$schema = self::responseData($operationId, 422);
		self::assertConforms($schema, $middlewareBody);
		self::assertConforms($schema, $controllerBody);
		self::assertConforms($schema, $renewPromptBody);
		self::assertConforms($schema, $loginRequiredBody);
	}

	public static function runtimeMetadataProvider(): array {
		return [
			'envelope' => [['filesCount' => 2]],
			'pdf file' => [['extension' => 'pdf', 'p' => 1, 'd' => [['w' => 595.0, 'h' => 842.0]], 'pdfVersion' => '1.7']],
			'file without extension' => [['pdfVersion' => '1.7', 'original_file_deleted' => true]],
		];
	}

	#[DataProvider('runtimeMetadataProvider')]
	public function testRuntimeMetadataAcceptsWhatTheDatabaseStores(array $metadata): void {
		// file-upload, file-add-file-to-envelope and file-list return the stored metadata:
		// an envelope only has filesCount, so extension cannot be required.
		self::assertConforms(self::component('FileRuntimeMetadata'), $metadata);
	}

	public function testPfxDataMatchesWhatTheCertificateParserSends(): void {
		// Same keys as AEngineHandler::parseX509(): openssl_x509_parse() plus valid_from/valid_to.
		$key = openssl_pkey_new();
		$csr = openssl_csr_new(['commonName' => 'Signer', 'organizationName' => 'Org'], $key);
		$certificate = openssl_csr_sign($csr, null, $key, 1);
		$parsed = openssl_x509_parse(openssl_x509_read($certificate));
		self::assertArrayNotHasKey('validate', $parsed);
		$parsed['valid_from'] = date(DATE_ATOM, $parsed['validFrom_time_t']);
		$parsed['valid_to'] = date(DATE_ATOM, $parsed['validTo_time_t']);

		self::assertConforms(self::responseData('account-read-pfx-data', 202), $parsed);
		$missing = $parsed;
		unset($missing['valid_to']);
		self::assertNotSame([], self::errors(self::responseData('account-read-pfx-data', 202), $missing));
	}

	public function testPfxDataWithoutExtensionsSerializesAsAnObject(): void {
		// openssl_x509_parse() returns [] for a certificate without extensions, which JSON writes as [].
		$key = openssl_pkey_new();
		$csr = openssl_csr_new(['commonName' => 'Signer'], $key);
		$certificate = openssl_csr_sign($csr, null, $key, 1);
		$parsed = openssl_x509_parse(openssl_x509_read($certificate));
		$parsed['extensions'] = [];
		$parsed['valid_from'] = date(DATE_ATOM, $parsed['validFrom_time_t']);
		$parsed['valid_to'] = date(DATE_ATOM, $parsed['validTo_time_t']);
		$schema = self::responseData('account-read-pfx-data', 202);

		self::assertNotSame([], self::errors($schema, $parsed));
		// AccountController::readPfxData() sends an empty object instead.
		$parsed['extensions'] = new \stdClass();
		self::assertConforms($schema, $parsed);
	}

	public function testValidatedFileDoesNotRequireDocMdpLevel(): void {
		// A PDF that is not registered in LibreSign has no stored DocMDP level to report.
		$schemas = self::spec()['components']['schemas'];

		self::assertNotContains('docmdpLevel', $schemas['ValidatedFile']['required']);
		self::assertSame('integer', $schemas['ValidatedFile']['properties']['docmdpLevel']['type']);
		// Registered files always carry it.
		self::assertContains('docmdpLevel', $schemas['FileSummary']['required']);
		self::assertContains('docmdpLevel', $schemas['DetailedFile']['required']);
	}

	public function testValidatorRejectsWhatTheContractForbids(): void {
		// Guards the helper above: a validator that accepts everything proves nothing.
		$schema = self::component('IdentifyAccount');
		$valid = ['identify' => 'a', 'isNoUser' => false, 'displayName' => 'A', 'subname' => 'a', 'method' => 'account'];

		self::assertSame([], self::errors($schema, $valid));
		self::assertNotSame([], self::errors($schema, ['method' => 'bogus'] + $valid));
		self::assertNotSame([], self::errors($schema, array_diff_key($valid, ['subname' => 1])));
		self::assertNotSame([], self::errors(self::component('PublicValidationEffectivePoliciesResponse'), ['policies' => []]));
		self::assertNotSame([], self::errors(['type' => 'integer', 'minimum' => 0], -1));
		self::assertNotSame([], self::errors(['oneOf' => [['type' => 'integer'], ['type' => 'number']]], 1));
	}
}
