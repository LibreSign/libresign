<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use Behat\Hook\AfterSuite;
use Behat\Hook\BeforeScenario;
use Behat\Hook\BeforeSuite;
use Behat\Step\DataTable;
use Behat\Step\Given;
use Behat\Step\When;
use Behat\Testwork\Hook\Scope\BeforeSuiteScope;
use LibreSign\Behat\MailpitExtension\Context\OpenedEmailStorageAwareContext;
use LibreSign\Behat\MailpitExtension\Service\OpenedEmailStorage;
use Libresign\NextcloudBehat\NextcloudApiContext;
use Webmozart\Assert\Assert;

/**
 * Defines application features from the specific context.
 */
class FeatureContext extends NextcloudApiContext implements OpenedEmailStorageAwareContext {
	private OpenedEmailStorage $openedEmailStorage;

	#[BeforeSuite()]
	public static function beforeSuite(BeforeSuiteScope $scope):void {
		parent::beforeSuite($scope);
		FixtureHttpServer::start();
		self::runCommand('config:system:set debug --value true --type boolean');
		self::runCommand('config:system:set allow_local_remote_servers --value true --type boolean');
		self::runCommand('app:enable --force libresign');
		self::runCommand('app:enable --force notifications');
	}

	#[AfterSuite()]
	public static function afterSuite(): void {
		FixtureHttpServer::stop();
	}

	#[BeforeScenario()]
	public static function beforeScenario(): void {
		parent::beforeScenario();
		self::runCommand('libresign:developer:reset --all');
	}

	public function setOpenedEmailStorage(OpenedEmailStorage $storage): void {
		$this->openedEmailStorage = $storage;
	}

	protected function beforeRequest(string $fullUrl, array $options): array {
		[$fullUrl, $options] = parent::beforeRequest($fullUrl, $options);
		// Anonymous signing requests share a browser session, just like authenticated requests.
		$options['cookies'] ??= $this->getUserCookieJar($this->currentUser);
		$options = $this->parseFormParams($options);
		$fullUrl = $this->parseText($fullUrl);
		return [$fullUrl, $options];
	}

	protected function parseText(string $text): string {
		$fields = $this->fields;
		$fields['BASE_URL'] = $this->baseUrl . '/index.php';
		$fields['TSA_URL'] = getenv('LIBRESIGN_TSA_URL') ?: 'https://freetsa.org/tsr';
		$fields['SMALL_VALID_PDF_BASE64'] = $this->getSmallValidPdfBase64();
		$fields['SMALL_VALID_PDF_URL'] = FixtureHttpServer::getSmallValidPdfUrl();
		$patterns = [];
		$replacements = [];
		foreach ($fields as $key => $value) {
			$patterns[] = '/<' . $key . '>/';
			$replacements[] = $value;
		}
		$text = preg_replace($patterns, $replacements, $text);
		$text = parent::parseText($text);
		return $text;
	}

	/**
	 * Inline PDF fixture for Behat requests that do not need to exercise url download.
	 *
	 * Prefer this over url→the Behat Nextcloud server. For url coverage use <SMALL_VALID_PDF_URL>,
	 * which is served by FixtureHttpServer on a separate local port.
	 */
	private function getSmallValidPdfBase64(): string {
		$pdfPath = __DIR__ . '/../../../php/fixtures/pdfs/small_valid.pdf';
		$contents = file_get_contents($pdfPath);
		Assert::notSame($contents, false, 'Demo PDF fixture missing: ' . $pdfPath);
		return 'data:application/pdf;base64,' . base64_encode($contents);
	}

	#[Given('I fetch the signer UUID from opened email')]
	public function iFetchTheLinkOnOpenedEmail(): void {
		if (!$this->openedEmailStorage->hasOpenedEmail()) {
			throw new RuntimeException('No email opened, unable to do something!');
		}

		/** @var \rpkamp\Mailhog\Message\Message $openedEmail */
		$openedEmail = $this->openedEmailStorage->getOpenedEmail();
		preg_match('/p\/sign\/(?<uuid>[\w-]+)"/', $openedEmail->body, $matches);
		Assert::keyExists($matches, 'uuid', 'UUID not found on email');
		$this->fields['SIGN_REQUEST_UUID'] = $matches['uuid'];
	}

	#[\Behat\Step\Then('the direct-sign response should contain a signed PDF named :filename')]
	public function assertDirectSignedPdfResponse(string $filename): void {
		Assert::same($this->response->getStatusCode(), 200);
		Assert::contains($this->response->getHeaderLine('Content-Type'), 'application/pdf');
		Assert::same($this->response->getHeaderLine('Cache-Control'), 'no-store');
		Assert::stringNotEmpty($this->response->getHeaderLine('X-LibreSign-File-UUID'));
		$disposition = $this->response->getHeaderLine('Content-Disposition');
		Assert::contains($disposition, 'attachment;');
		Assert::regex(
			$disposition,
			'/filename="?' . preg_quote(pathinfo($filename, PATHINFO_FILENAME), '/') . '(?:\.signed_\d+)?\.pdf"?/i',
		);

		$body = $this->response->getBody();
		$body->rewind();
		$pdf = $body->getContents();
		Assert::startsWith($pdf, '%PDF-');
		Assert::contains($pdf, '/ByteRange');
		Assert::greaterThan(strlen($pdf), 1024);
	}

	#[Given('I retrieve the Nextcloud node ID for :path as :alias')]
	public function retrieveNodeIdForPdf(string $path, string $alias): void {
		$this->sendWebDavRequest('admin', 'PROPFIND', $path, <<<'XML'
			<?xml version="1.0"?>
			<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">
			  <d:prop><oc:fileid/></d:prop>
			</d:propfind>
			XML, ['Depth' => '0']);
		$this->fetchWebDavPropertyTo('oc:fileid', $alias);
		$id = trim($this->fields[$alias]);
		Assert::regex($id, '/^[1-9][0-9]*$/', 'Nextcloud WebDAV fileid must be positive');
		$this->fields[$alias] = $id;
	}

	#[\Behat\Step\When('I directly sign PDF :filename using the stored WebDAV node ID :alias')]
	public function signPdfUsingWebDavNodeId(string $filename, string $alias): void {
		Assert::keyExists($this->fields, $alias, 'WebDAV node ID was not fetched');
		$nodeId = $this->fields[$alias];
		Assert::regex($nodeId, '/^[1-9][0-9]*$/', 'Invalid WebDAV node ID');
		$this->sendOCSRequest('post', '/apps/libresign/api/v1/sign/direct', [
			'file' => ['nodeId' => (int)$nodeId],
			'name' => $filename,
			'method' => 'clickToSign',
		]);
	}

	#[Given('user :user uploads the valid PDF fixture to :path')]
	public function uploadValidPdfFixture(string $user, string $path): void {
		$pdf = file_get_contents(__DIR__ . '/../../../php/fixtures/pdfs/small_valid.pdf');
		Assert::stringNotEmpty($pdf, 'The PDF fixture must exist');
		$this->sendWebDavRequest($user, 'PUT', $path, $pdf);
		Assert::inArray($this->response->getStatusCode(), [201, 204]);
	}

	#[Given('I send a file to be signed')]
	public function iSendAFileToBeSigned(DataTable $body): void {
		$this->sendOCSRequest('post', '/apps/libresign/api/v1/request-signature', $body);
	}

	#[Given('follow the link on opened email')]
	public function followTheLinkOnOpenedEmail(): void {
		if (!$this->openedEmailStorage->hasOpenedEmail()) {
			throw new RuntimeException('No email opened, unable to do something!');
		}

		/** @var \LibreSign\Mailpit\Message\Message $openedEmail */
		$openedEmail = $this->openedEmailStorage->getOpenedEmail();
		preg_match('/p\/sign\/(?<uuid>[\w-]+)"/', $openedEmail->body, $matches);

		$this->sendRequest('get', '/apps/libresign/p/sign/' . $matches['uuid']);
	}

	#[Given('reset :type of user :user')]
	public function resetNotifications($type, $user): void {
		self::runCommand('libresign:developer:reset --' . $type . '=' . $user);
	}

	#[Given('activity preference :key for user :user is set to :value')]
	public static function setActivityPreference(string $key, string $user, string $value): void {
		$php = <<<'PHP'
			require $argv[1] . '/lib/base.php';

			\OCP\Server::get(\OCP\Config\IUserConfig::class)
				->setValueString($argv[2], 'activity', $argv[3], $argv[4]);
			PHP;

		self::runNextcloudPhp($php, $user, $key, $value);
	}

	#[Given('the signature request notifications were sent :days days ago')]
	public static function ageSignatureRequestNotifications(int $days): void {
		$php = <<<'PHP'
			require $argv[1] . '/lib/base.php';

			$db = \OCP\Server::get(\OCP\IDBConnection::class);
			$select = $db->getQueryBuilder();
			$rows = $select->select('id', 'metadata')
				->from('libresign_sign_request')
				->executeQuery()
				->fetchAll();
			foreach ($rows as $row) {
				$metadata = json_decode($row['metadata'] ?? '', true) ?: [];
				foreach (array_keys($metadata['notify'] ?? []) as $key) {
					$metadata['notify'][$key]['date'] -= (int)$argv[2] * 86400;
				}
				$update = $db->getQueryBuilder();
				$update->update('libresign_sign_request')
					->set('metadata', $update->createNamedParameter(json_encode($metadata)))
					->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
					->executeStatement();
			}
			PHP;

		self::runNextcloudPhp($php, (string)$days);
	}

	#[When('the automatic reminders are sent')]
	public static function sendAutomaticReminders(): void {
		$php = <<<'PHP'
			require $argv[1] . '/lib/base.php';

			\OC_App::loadApps();
			\OCP\Server::get(\OCA\Libresign\BackgroundJob\Reminder::class)->run(null);
			PHP;

		self::runNextcloudPhp($php);
	}

	private static function runNextcloudPhp(string $php, string ...$arguments): void {
		$command = 'php -r ' . escapeshellarg($php) . ' -- <nextcloudRootDir>';
		foreach ($arguments as $argument) {
			$command .= ' ' . escapeshellarg($argument);
		}
		self::runBashCommandWithResultCode($command, 0);
	}

	#[Given('user :user has the following notifications')]
	public function userNotifications(string $user, ?DataTable $body = null): void {
		$this->setCurrentUser($user);
		$this->sendOCSRequest(
			'GET', '/apps/notifications/api/v2/notifications'
		);

		$jsonBody = json_decode($this->response->getBody()->getContents(), true);
		if ($this->response->getStatusCode() === 500) {
			throw new Exception('Internal failure when access notifications endpoint');
		}
		$data = $jsonBody['ocs']['data'];

		if ($body === null) {
			Assert::count($data, 0);
			return;
		}
		$expectedValues = $body->asMaps();
		foreach ($expectedValues as $expected) {
			ksort($expected);
			$found = false;
			foreach ($data as $actual) {
				$actualIntersect = array_filter(
					$actual,
					function ($k) use ($expected):bool {
						return isset($expected[$k]);
					},
					ARRAY_FILTER_USE_KEY,
				);
				ksort($actualIntersect);
				if ($expected === $actualIntersect) {
					$found = true;
					break;
				}
			}
			if (!$found) {
				throw new Exception('Notification not found: ' . json_encode($expected));
			}
		}
	}

	#[Given('I fetch the signer UUID from notification')]
	public function iFetchTheSignerUuidFromNotification(): void {
		$this->sendOCSRequest(
			'GET', '/apps/notifications/api/v2/notifications'
		);

		$jsonBody = json_decode($this->response->getBody()->getContents(), true);
		$data = $jsonBody['ocs']['data'];

		$found = array_filter(
			$data,
			function ($notification):bool {
				return $notification['subject'] === 'admin requested your signature on document';
			}
		);
		if (empty($found)) {
			throw new Exception('Notification with the subject [admin requested your signature on document] not found');
		}
		$found = current($found);

		preg_match('/f\/sign\/(?<uuid>[\w-]+)\/pdf$/', $found['link'], $matches);
		Assert::keyExists($matches, 'uuid', 'UUID not found on email');
		$this->fields['SIGN_REQUEST_UUID'] = $matches['uuid'];
	}

	#[Given('user :user uploads file :source to :path')]
	public function userUploadsFileTo(string $user, string $source, string $path): void {
		$filePath = __DIR__ . '/../assets/' . $source;
		$content = file_exists($filePath) ? file_get_contents($filePath) : "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/MediaBox[0 0 612 792]/Parent 2 0 R/Resources<<>>>>endobj\nxref\n0 4\n0000000000 65535 f\n0000000009 00000 n\n0000000052 00000 n\n0000000101 00000 n\ntrailer<</Size 4/Root 1 0 R>>\nstartxref\n178\n%%EOF";
		$this->sendWebDavRequest($user, 'PUT', $path, $content);
		Assert::inArray($this->response->getStatusCode(), [201, 204], 'Failed to upload file');
	}

	#[Given('user :user gets WebDAV properties for :path')]
	public function userGetsWebDavPropertiesFor(string $user, string $path): void {
		$body = <<<XML
			<?xml version="1.0"?>
			<d:propfind xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns" xmlns:oc="http://owncloud.org/ns">
			  <d:prop>
			    <nc:fileid/>
			    <nc:libresign-signature-status/>
			    <nc:libresign-signed-node-id/>
			  </d:prop>
			</d:propfind>
			XML;
		$this->sendWebDavRequest($user, 'PROPFIND', $path, $body, ['Depth' => '0']);
	}
}
