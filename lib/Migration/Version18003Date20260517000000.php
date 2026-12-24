<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Migration;

use Closure;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Enum\SignatureFlow;
use OCA\Libresign\Service\Policy\Provider\CollectMetadata\CollectMetadataPolicy;
use OCA\Libresign\Service\Policy\Provider\Confetti\ConfettiPolicy;
use OCA\Libresign\Service\Policy\Provider\CrlValidation\CrlValidationPolicy;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Policy\Provider\Envelope\EnvelopePolicy;
use OCA\Libresign\Service\Policy\Provider\ExpirationRules\ExpirationRulesPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicyValue;
use OCA\Libresign\Service\Policy\Provider\IdentificationDocuments\IdentificationDocumentsPolicy;
use OCA\Libresign\Service\Policy\Provider\IdentifyMethods\IdentifyMethodsPolicyValue;
use OCA\Libresign\Service\Policy\Provider\Reminder\ReminderPolicy;
use OCA\Libresign\Service\Policy\Provider\Reminder\ReminderPolicyValue;
use OCA\Libresign\Service\Policy\Provider\RequestSignGroups\RequestSignGroupsPolicy;
use OCA\Libresign\Service\Policy\Provider\RequestSignGroups\RequestSignGroupsPolicyValue;
use OCA\Libresign\Service\Policy\Provider\Signature\SignatureFlowPolicy;
use OCA\Libresign\Service\Policy\Provider\SignatureText\SignatureTextPolicyValue;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicy;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicyValue;
use OCA\Libresign\Service\Policy\Provider\Worker\WorkerConfigPolicy;
use OCP\DB\ISchemaWrapper;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version18003Date20260517000000 extends SimpleMigrationStep {
	private const string LEGACY_SIGNATURE_TEXT_SYSTEM_APP_CONFIG_KEY = 'signature_text';
	private const string LEGACY_SIGNATURE_TEXT_TEMPLATE_KEY = 'signature_text_template';
	private const string LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY = 'template_font_size';
	private const string LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY = 'signature_width';
	private const string LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY = 'signature_height';
	private const string LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY = 'signature_font_size';
	private const string LEGACY_SIGNATURE_TEXT_BACKGROUND_TYPE_KEY = 'signature_background_type';
	private const string LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY = 'signature_render_mode';
	private const string IDENTIFICATION_DOCUMENTS_MIGRATION_BACKUP_KEY = 'migration_18003_identification_documents_backup';

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	#[\Override]
	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->migrateLegacyFooterSettings();
		$this->migrateCollectMetadataType();
		$this->migrateIdentificationDocumentsType();
		$this->migrateEnvelopeType();
		$this->migrateCrlValidationType();
		$this->migrateConfettiType();
		$this->migrateDocMdpLevelType();
		$this->migrateGroupsRequestSignType();
		$this->migrateSignatureFlowSettings();
		$this->migrateSignatureTextSettingsType();
		$this->migrateReminderSettings();
		$this->migrateExpirationRulesType();
		$this->migrateIdentifyMethodsType();
		$this->migrateTsaSettings();
		$this->migrateWorkerConfig();
	}

	private function migrateTsaSettings(): void {
		$existingConsolidated = $this->readLegacyString(TsaPolicy::SYSTEM_APP_CONFIG_KEY);
		$legacyTsaPassword = $this->readLegacyString('tsa_password');
		$existingPolicyPassword = $this->readLegacyString(TsaPolicy::PASSWORD_APP_CONFIG_KEY);
		if ($existingConsolidated !== null && trim($existingConsolidated) !== '') {
			$this->migrateTsaPassword($legacyTsaPassword, $existingPolicyPassword);
			$this->deleteLegacyTsaNonSensitiveKeys();
			return;
		}

		$tsaUrl = $this->readLegacyString('tsa_url');
		$tsaPolicyOid = $this->readLegacyString('tsa_policy_oid');
		$tsaAuthType = $this->readLegacyString('tsa_auth_type');
		$tsaUsername = $this->readLegacyString('tsa_username');

		if ($tsaUrl === null && $tsaPolicyOid === null && $tsaAuthType === null && $tsaUsername === null) {
			return;
		}

		$encoded = TsaPolicyValue::encode([
			'url' => $tsaUrl ?? '',
			'policy_oid' => $tsaPolicyOid ?? '',
			'auth_type' => $tsaAuthType ?? 'none',
			'username' => $tsaUsername ?? '',
		]);

		$this->migrateTsaPassword($legacyTsaPassword, $existingPolicyPassword);
		$this->deleteLegacyTsaNonSensitiveKeys();
		$this->appConfig->setValueString(Application::APP_ID, TsaPolicy::SYSTEM_APP_CONFIG_KEY, $encoded);
	}

	private function migrateTsaPassword(?string $legacyTsaPassword, ?string $existingPolicyPassword): void {
		if (($existingPolicyPassword === null || trim($existingPolicyPassword) === '')
			&& $legacyTsaPassword !== null
			&& trim($legacyTsaPassword) !== '') {
			$this->appConfig->setValueString(
				Application::APP_ID,
				TsaPolicy::PASSWORD_APP_CONFIG_KEY,
				$legacyTsaPassword,
				sensitive: true,
			);
		}

		if ($legacyTsaPassword !== null) {
			$this->appConfig->deleteKey(Application::APP_ID, 'tsa_password');
		}
	}

	private function deleteLegacyTsaNonSensitiveKeys(): void {
		$this->appConfig->deleteKey(Application::APP_ID, 'tsa_url');
		$this->appConfig->deleteKey(Application::APP_ID, 'tsa_policy_oid');
		$this->appConfig->deleteKey(Application::APP_ID, 'tsa_auth_type');
		$this->appConfig->deleteKey(Application::APP_ID, 'tsa_username');
	}

	private function migrateExpirationRulesType(): void {
		$this->migrateIntType(ExpirationRulesPolicy::KEY_MAXIMUM_VALIDITY, ExpirationRulesPolicy::DEFAULT_MAXIMUM_VALIDITY, false);
		$this->migrateIntType(ExpirationRulesPolicy::KEY_RENEWAL_INTERVAL, ExpirationRulesPolicy::DEFAULT_RENEWAL_INTERVAL, false);
		$this->migrateIntType(ExpirationRulesPolicy::KEY_EXPIRY_IN_DAYS, ExpirationRulesPolicy::DEFAULT_EXPIRY_IN_DAYS, true);
	}

	private function migrateIntType(string $key, int $default, bool $enforcePositive): void {
		$legacyValue = $this->readLegacyString($key);
		if ($legacyValue === null || trim($legacyValue) === '' || !is_numeric($legacyValue)) {
			return;
		}

		$parsed = (int)$legacyValue;
		$normalized = $enforcePositive
			? ($parsed > 0 ? $parsed : $default)
			: max(0, $parsed);

		$this->appConfig->deleteKey(Application::APP_ID, $key);
		$this->appConfig->setValueInt(Application::APP_ID, $key, $normalized);
	}

	private function migrateReminderSettings(): void {
		$existingConsolidated = $this->readLegacyString(ReminderPolicy::SYSTEM_APP_CONFIG_KEY);
		if ($existingConsolidated !== null && trim($existingConsolidated) !== '') {
			$this->deleteLegacyReminderKeys();
			return;
		}

		$daysBefore = $this->readLegacyString('reminder_days_before');
		$daysBetween = $this->readLegacyString('reminder_days_between');
		$max = $this->readLegacyString('reminder_max');
		$sendTimer = $this->readLegacyString('reminder_send_timer');

		if ($daysBefore === null && $daysBetween === null && $max === null && $sendTimer === null) {
			return;
		}

		$encoded = ReminderPolicyValue::encode([
			'days_before' => $daysBefore,
			'days_between' => $daysBetween,
			'max' => $max,
			'send_timer' => $sendTimer,
		]);

		$this->deleteLegacyReminderKeys();
		$this->appConfig->setValueString(Application::APP_ID, ReminderPolicy::SYSTEM_APP_CONFIG_KEY, $encoded);
	}

	private function deleteLegacyReminderKeys(): void {
		$this->appConfig->deleteKey(Application::APP_ID, 'reminder_days_before');
		$this->appConfig->deleteKey(Application::APP_ID, 'reminder_days_between');
		$this->appConfig->deleteKey(Application::APP_ID, 'reminder_max');
		$this->appConfig->deleteKey(Application::APP_ID, 'reminder_send_timer');
	}

	private function migrateCollectMetadataType(): void {
		$this->migrateBoolType(CollectMetadataPolicy::SYSTEM_APP_CONFIG_KEY, false);
	}

	private function migrateIdentificationDocumentsType(): void {
		$key = IdentificationDocumentsPolicy::SYSTEM_APP_CONFIG_KEY;
		$values = $this->appConfig->getAllValues(Application::APP_ID);
		$currentValue = $values[$key] ?? null;
		$backupValue = $values[self::IDENTIFICATION_DOCUMENTS_MIGRATION_BACKUP_KEY] ?? null;
		$currentPayload = $this->normalizeIdentificationDocumentsPayload($currentValue);
		$backupPayload = $this->normalizeIdentificationDocumentsPayload($backupValue);

		if (is_array($currentValue) && $currentPayload !== null) {
			$this->appConfig->deleteKey(Application::APP_ID, self::IDENTIFICATION_DOCUMENTS_MIGRATION_BACKUP_KEY);
			$this->appConfig->deleteKey(Application::APP_ID, 'approval_group');
			return;
		}

		if ($backupPayload !== null) {
			$consolidatedValue = $backupPayload;
		} elseif ($currentPayload !== null) {
			$consolidatedValue = $currentPayload;
		} else {
			if (!$this->isSupportedLegacyIdentificationDocumentsValue($currentValue)) {
				throw new \UnexpectedValueException('Cannot safely migrate identification_documents with an unexpected value type or format');
			}

			$legacyApprovalGroup = $this->normalizeLegacyApprovalGroup($values['approval_group'] ?? null);
			$consolidatedValue = [
				'enabled' => $this->toBool($currentValue, false),
				'approvers' => $legacyApprovalGroup !== [] ? $legacyApprovalGroup : ['admin'],
			];
		}

		if ($backupPayload === null) {
			$this->appConfig->setValueArray(
				Application::APP_ID,
				self::IDENTIFICATION_DOCUMENTS_MIGRATION_BACKUP_KEY,
				$consolidatedValue,
			);
		}

		$this->appConfig->deleteKey(Application::APP_ID, $key);
		$this->appConfig->setValueArray(Application::APP_ID, $key, $consolidatedValue);

		$this->appConfig->deleteKey(Application::APP_ID, self::IDENTIFICATION_DOCUMENTS_MIGRATION_BACKUP_KEY);
		$this->appConfig->deleteKey(Application::APP_ID, 'approval_group');
	}

	/**
	 * @return null|array{enabled: bool, approvers: array}
	 */
	private function normalizeIdentificationDocumentsPayload(mixed $value): ?array {
		if (is_string($value)) {
			$decoded = json_decode($value, true);
			$value = is_array($decoded) ? $decoded : null;
		}

		if (!is_array($value)
			|| !array_key_exists('enabled', $value)
			|| !is_bool($value['enabled'])
			|| !array_key_exists('approvers', $value)
			|| !is_array($value['approvers'])
		) {
			return null;
		}

		return [
			'enabled' => $value['enabled'],
			'approvers' => array_values($value['approvers']),
		];
	}

	private function isSupportedLegacyIdentificationDocumentsValue(mixed $value): bool {
		if ($value === null || is_bool($value)) {
			return true;
		}

		if (!is_string($value)) {
			return false;
		}

		return in_array(strtolower(trim($value)), ['', '0', '1', 'false', 'true', 'no', 'yes', 'off', 'on'], true);
	}

	/**
	 * @return list<string>
	 */
	private function normalizeLegacyApprovalGroup(mixed $value): array {
		if (is_string($value)) {
			$decoded = json_decode($value, true);
			$value = is_array($decoded) ? $decoded : [];
		}

		if (!is_array($value)) {
			return [];
		}

		return array_values(array_filter(
			array_map(strval(...), $value),
			static fn (string $group): bool => $group !== '',
		));
	}

	private function migrateEnvelopeType(): void {
		$this->migrateBoolType(EnvelopePolicy::SYSTEM_APP_CONFIG_KEY, true);
	}

	private function migrateCrlValidationType(): void {
		$this->migrateBoolType(CrlValidationPolicy::SYSTEM_APP_CONFIG_KEY, true);
	}

	private function migrateConfettiType(): void {
		$this->migrateBoolType(ConfettiPolicy::SYSTEM_APP_CONFIG_KEY, true);
	}

	private function migrateBoolType(string $key, bool $default): void {
		$legacyValue = $this->readLegacyString($key);
		if ($legacyValue === null || trim($legacyValue) === '') {
			return;
		}

		$normalized = filter_var($legacyValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		if ($normalized === null) {
			return;
		}

		$this->appConfig->deleteKey(Application::APP_ID, $key);
		$this->appConfig->setValueBool(Application::APP_ID, $key, $normalized ?? $default);
	}

	private function migrateSignatureFlowSettings(): void {
		$currentSystemValue = $this->readLegacyString(SignatureFlowPolicy::SYSTEM_APP_CONFIG_KEY);
		if ($currentSystemValue !== null && trim($currentSystemValue) !== '') {
			$normalizedSystemValue = $this->normalizeSignatureFlowValue($currentSystemValue);
			if ($normalizedSystemValue !== $currentSystemValue) {
				$this->appConfig->deleteKey(Application::APP_ID, SignatureFlowPolicy::SYSTEM_APP_CONFIG_KEY);
				$this->appConfig->setValueString(Application::APP_ID, SignatureFlowPolicy::SYSTEM_APP_CONFIG_KEY, $normalizedSystemValue);
			}

			return;
		}

		$legacyValue = $this->readLegacyString(SignatureFlowPolicy::KEY);
		if ($legacyValue === null || trim($legacyValue) === '') {
			return;
		}

		$this->appConfig->setValueString(
			Application::APP_ID,
			SignatureFlowPolicy::SYSTEM_APP_CONFIG_KEY,
			$this->normalizeSignatureFlowValue($legacyValue),
		);
		$this->appConfig->deleteKey(Application::APP_ID, SignatureFlowPolicy::KEY);
	}

	private function normalizeSignatureFlowValue(string $value): string {
		$normalized = strtolower(trim($value));

		return match ($normalized) {
			SignatureFlow::NONE->value,
			'0' => SignatureFlow::NONE->value,
			SignatureFlow::PARALLEL->value,
			'1' => SignatureFlow::PARALLEL->value,
			SignatureFlow::ORDERED_NUMERIC->value,
			'2' => SignatureFlow::ORDERED_NUMERIC->value,
			default => SignatureFlow::NONE->value,
		};
	}

	private function migrateSignatureTextSettingsType(): void {
		$legacyTemplate = $this->readLegacyString(self::LEGACY_SIGNATURE_TEXT_TEMPLATE_KEY);
		// These keys may be stored as float (type 16) by a previous migration (Version17003);
		// readLegacyFloat falls back to getValueFloat when getValueString throws AppConfigTypeConflictException.
		$legacyTemplateFontSize = $this->readLegacyFloat(self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY);
		$legacySignatureFontSize = $this->readLegacyFloat(self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY);
		$legacySignatureWidth = $this->readLegacyFloat(self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY);
		$legacySignatureHeight = $this->readLegacyFloat(self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY);
		$legacyBackgroundType = $this->readLegacyString(self::LEGACY_SIGNATURE_TEXT_BACKGROUND_TYPE_KEY);
		$legacyRenderMode = $this->readLegacyString(self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY);

		$hasLegacyValues = ($legacyTemplate !== null && trim($legacyTemplate) !== '')
			|| $legacyTemplateFontSize !== null
			|| $legacySignatureFontSize !== null
			|| $legacySignatureWidth !== null
			|| $legacySignatureHeight !== null
			|| ($legacyBackgroundType !== null && trim($legacyBackgroundType) !== '')
			|| ($legacyRenderMode !== null && trim($legacyRenderMode) !== '');

		if (!$hasLegacyValues) {
			return;
		}

		// First, consolidate individual keys into a JSON payload
		$consolidatedValue = [
			'template' => $legacyTemplate ?? '',
			'template_font_size' => $legacyTemplateFontSize ?? SignatureTextPolicyValue::DEFAULT_TEMPLATE_FONT_SIZE,
			'signature_font_size' => $legacySignatureFontSize ?? SignatureTextPolicyValue::DEFAULT_SIGNATURE_FONT_SIZE,
			'signature_width' => $legacySignatureWidth ?? SignatureTextPolicyValue::DEFAULT_SIGNATURE_WIDTH,
			'signature_height' => $legacySignatureHeight ?? SignatureTextPolicyValue::DEFAULT_SIGNATURE_HEIGHT,
			'background_type' => $legacyBackgroundType ?? 'default',
			'render_mode' => $legacyRenderMode ?? 'default',
		];

		// Normalize and encode the consolidated value
		$encodedValue = $this->encodeSignatureTextPolicyValue($consolidatedValue);

		// Check if there's an existing consolidated value
		$existingValue = $this->appConfig->getValueString(
			Application::APP_ID,
			self::LEGACY_SIGNATURE_TEXT_SYSTEM_APP_CONFIG_KEY,
			'',
		);

		// Only update if we have legacy values or no existing consolidated value
		if (!empty($existingValue) && $existingValue !== '') {
			// Already consolidated, just clean up legacy keys
			$this->deleteLegacySignatureTextKeys();
			return;
		}

		// Delete all individual legacy keys
		$this->deleteLegacySignatureTextKeys();

		// Save the consolidated JSON value
		$this->appConfig->setValueString(
			Application::APP_ID,
			self::LEGACY_SIGNATURE_TEXT_SYSTEM_APP_CONFIG_KEY,
			$encodedValue,
		);
	}

	private function deleteLegacySignatureTextKeys(): void {
		$legacyKeys = [
			self::LEGACY_SIGNATURE_TEXT_TEMPLATE_KEY,
			self::LEGACY_SIGNATURE_TEXT_TEMPLATE_FONT_SIZE_KEY,
			self::LEGACY_SIGNATURE_TEXT_SIGNATURE_WIDTH_KEY,
			self::LEGACY_SIGNATURE_TEXT_SIGNATURE_HEIGHT_KEY,
			self::LEGACY_SIGNATURE_TEXT_SIGNATURE_FONT_SIZE_KEY,
			self::LEGACY_SIGNATURE_TEXT_RENDER_MODE_KEY,
			self::LEGACY_SIGNATURE_TEXT_BACKGROUND_TYPE_KEY,
		];

		foreach ($legacyKeys as $key) {
			$this->appConfig->deleteKey(Application::APP_ID, $key);
		}
	}

	/**
	 * @param array<string, mixed> $rawValue
	 */
	private function encodeSignatureTextPolicyValue(array $rawValue): string {
		$renderMode = strtolower(trim((string)($rawValue['render_mode'] ?? 'default')));
		if (!in_array($renderMode, ['default', 'graphic', 'text'], true)) {
			$renderMode = 'default';
		}

		$backgroundType = strtolower(trim((string)($rawValue['background_type'] ?? 'default')));
		if (!in_array($backgroundType, ['default', 'custom', 'deleted'], true)) {
			$backgroundType = 'default';
		}

		$normalized = [
			'template' => (string)($rawValue['template'] ?? ''),
			'template_font_size' => max(0.1, (float)($rawValue['template_font_size'] ?? SignatureTextPolicyValue::DEFAULT_TEMPLATE_FONT_SIZE)),
			'signature_font_size' => max(0.1, (float)($rawValue['signature_font_size'] ?? SignatureTextPolicyValue::DEFAULT_SIGNATURE_FONT_SIZE)),
			'signature_width' => max(0.1, (float)($rawValue['signature_width'] ?? SignatureTextPolicyValue::DEFAULT_SIGNATURE_WIDTH)),
			'signature_height' => max(0.1, (float)($rawValue['signature_height'] ?? SignatureTextPolicyValue::DEFAULT_SIGNATURE_HEIGHT)),
			'background_type' => $backgroundType,
			'render_mode' => $renderMode,
		];

		return json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
	}

	private function migrateGroupsRequestSignType(): void {
		$legacyValue = $this->readLegacyString(RequestSignGroupsPolicy::SYSTEM_APP_CONFIG_KEY);
		if ($legacyValue !== null) {
			if ($legacyValue === '') {
				return;
			}

			$this->appConfig->deleteKey(Application::APP_ID, RequestSignGroupsPolicy::SYSTEM_APP_CONFIG_KEY);
			$this->appConfig->setValueString(
				Application::APP_ID,
				RequestSignGroupsPolicy::SYSTEM_APP_CONFIG_KEY,
				RequestSignGroupsPolicyValue::encode($legacyValue),
			);
			return;
		}

		$typedValue = $this->appConfig->getValueArray(
			Application::APP_ID,
			RequestSignGroupsPolicy::SYSTEM_APP_CONFIG_KEY,
			RequestSignGroupsPolicyValue::DEFAULT_ALLOW_GROUPS,
		);

		$this->appConfig->deleteKey(Application::APP_ID, RequestSignGroupsPolicy::SYSTEM_APP_CONFIG_KEY);
		$this->appConfig->setValueString(
			Application::APP_ID,
			RequestSignGroupsPolicy::SYSTEM_APP_CONFIG_KEY,
			RequestSignGroupsPolicyValue::encode($typedValue),
		);
	}

	private function migrateLegacyFooterSettings(): void {
		$legacyAddFooter = $this->readLegacyValue(FooterPolicy::KEY);
		$legacyWriteQrCodeOnFooter = $this->readLegacyBool('write_qrcode_on_footer', true);
		$legacyValidationSite = $this->readLegacyString('validation_site') ?? '';
		$legacyFooterTemplateIsDefault = $this->readLegacyBool('footer_template_is_default', true);

		$rawFooterPolicyValue = $legacyAddFooter;
		if (!$this->isStructuredFooterPayload($legacyAddFooter)) {
			$rawFooterPolicyValue = [
				'enabled' => $this->toBool($legacyAddFooter, true),
				'writeQrcodeOnFooter' => $legacyWriteQrCodeOnFooter,
				'validationSite' => $legacyValidationSite,
				'customizeFooterTemplate' => !$legacyFooterTemplateIsDefault,
			];
		}

		$encodedFooterPolicyValue = FooterPolicyValue::encode(
			FooterPolicyValue::normalize($rawFooterPolicyValue),
		);

		$this->appConfig->deleteKey(Application::APP_ID, FooterPolicy::KEY);
		$this->appConfig->setValueString(Application::APP_ID, FooterPolicy::KEY, $encodedFooterPolicyValue);
	}

	private function migrateDocMdpLevelType(): void {
		$legacyValue = $this->readLegacyString(DocMdpPolicy::SYSTEM_APP_CONFIG_KEY);
		if ($legacyValue === null || $legacyValue === '' || !is_numeric($legacyValue)) {
			return;
		}

		$this->appConfig->deleteKey(Application::APP_ID, DocMdpPolicy::SYSTEM_APP_CONFIG_KEY);
		$this->appConfig->setValueInt(Application::APP_ID, DocMdpPolicy::SYSTEM_APP_CONFIG_KEY, (int)$legacyValue);
	}

	private function migrateIdentifyMethodsType(): void {
		$legacyValue = $this->readLegacyString('identify_methods');
		if ($legacyValue === null || $legacyValue === '') {
			return;
		}

		$normalized = $this->normalizeIdentifyMethodsLegacyPayload($legacyValue);
		if ($normalized === null) {
			return;
		}

		$this->appConfig->deleteKey(Application::APP_ID, 'identify_methods');
		$this->appConfig->setValueArray(Application::APP_ID, 'identify_methods', $normalized);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function normalizeIdentifyMethodsLegacyPayload(mixed $rawValue): ?array {
		$decoded = $this->decodeIdentifyMethodsLegacyPayload($rawValue);
		if ($decoded === null) {
			return null;
		}

		if (array_is_list($decoded)) {
			$decoded = $this->wrapLegacyIdentifyMethodsListPayload($decoded);
		}

		$prepared = $this->normalizeLegacyIdentifyMethodsSignatureMethodEnabled($decoded);

		return IdentifyMethodsPolicyValue::normalize($prepared);
	}

	/**
	 * @param list<mixed> $payload
	 * @return array{factors: list<array<string, mixed>>}
	 */
	private function wrapLegacyIdentifyMethodsListPayload(array $payload): array {
		$factors = [];

		foreach ($payload as $entry) {
			if (is_string($entry) && trim($entry) !== '') {
				$factors[] = [
					'name' => trim($entry),
				];
				continue;
			}

			if (is_array($entry)) {
				$factors[] = $entry;
			}
		}

		return [
			'factors' => $factors,
		];
	}

	private function normalizeLegacyIdentifyMethodsSignatureMethodEnabled(mixed $payload): mixed {
		if (!is_array($payload)) {
			return $payload;
		}

		if (array_is_list($payload)) {
			$normalized = [];
			foreach ($payload as $entry) {
				$normalized[] = $this->normalizeLegacyIdentifyMethodsSignatureMethodEnabled($entry);
			}
			return $normalized;
		}

		if (isset($payload['signatureMethodEnabled']) && is_array($payload['signatureMethodEnabled'])) {
			$payload['signatureMethodEnabled'] = $this->normalizeLegacySignatureMethodEnabled($payload['signatureMethodEnabled']);
		}

		if (isset($payload['signatureMethods']) && is_array($payload['signatureMethods']) && array_is_list($payload['signatureMethods'])) {
			$payload['signatureMethods'] = $this->normalizeLegacySignatureMethods($payload['signatureMethods']);
		}

		if (isset($payload['factors']) && is_array($payload['factors'])) {
			$payload['factors'] = $this->normalizeLegacyIdentifyMethodsSignatureMethodEnabled($payload['factors']);
		}

		return $payload;
	}

	/**
	 * @param list<mixed> $value
	 * @return array<string, array{enabled: bool}>
	 */
	private function normalizeLegacySignatureMethods(array $value): array {
		$normalized = [];

		foreach ($value as $signatureMethodName) {
			if (!is_string($signatureMethodName) || trim($signatureMethodName) === '') {
				continue;
			}

			$normalized[trim($signatureMethodName)] = ['enabled' => false];
		}

		return $normalized;
	}

	/**
	 * @return array<mixed>|null
	 */
	private function decodeIdentifyMethodsLegacyPayload(mixed $rawValue): ?array {
		if (is_string($rawValue)) {
			$decoded = json_decode($rawValue, true);
			return is_array($decoded) ? $decoded : null;
		}

		return is_array($rawValue) ? $rawValue : null;
	}

	private function normalizeLegacySignatureMethodEnabled(array $value): ?string {
		foreach ($value as $signatureMethodName) {
			if (is_string($signatureMethodName) && trim($signatureMethodName) !== '') {
				return $signatureMethodName;
			}
		}

		return null;
	}

	private function readLegacyString(string $key): ?string {
		try {
			return $this->appConfig->getValueString(Application::APP_ID, $key, '');
		} catch (AppConfigTypeConflictException) {
			// The key is already stored in the target typed format
			return null;
		}
	}

	private function readLegacyFloat(string $key): ?float {
		try {
			$rawValue = $this->appConfig->getValueString(Application::APP_ID, $key, '');
			if ($rawValue === '') {
				return null;
			}

			return is_numeric($rawValue) ? (float)$rawValue : null;
		} catch (AppConfigTypeConflictException) {
			// Already stored as typed float (e.g. after Version17003 sanitised the value)
			try {
				return $this->appConfig->getValueFloat(Application::APP_ID, $key, -1.0) >= 0.0
					? $this->appConfig->getValueFloat(Application::APP_ID, $key, -1.0)
					: null;
			} catch (AppConfigTypeConflictException) {
				return null;
			}
		}
	}

	private function readLegacyValue(string $key): mixed {
		try {
			return $this->appConfig->getValueString(Application::APP_ID, $key, '');
		} catch (AppConfigTypeConflictException) {
			return $this->appConfig->getValueBool(Application::APP_ID, $key, true);
		}
	}

	private function readLegacyBool(string $key, bool $default): bool {
		try {
			$rawValue = $this->appConfig->getValueString(Application::APP_ID, $key, '');
			if ($rawValue === '') {
				return $default;
			}

			return in_array(strtolower(trim($rawValue)), ['1', 'true', 'yes', 'on'], true);
		} catch (AppConfigTypeConflictException) {
			return $this->appConfig->getValueBool(Application::APP_ID, $key, $default);
		}
	}

	private function isStructuredFooterPayload(mixed $value): bool {
		if (!is_string($value)) {
			return false;
		}

		$decoded = json_decode($value, true);
		if (!is_array($decoded)) {
			return false;
		}

		return array_key_exists('enabled', $decoded)
			|| array_key_exists('writeQrcodeOnFooter', $decoded)
			|| array_key_exists('validationSite', $decoded)
			|| array_key_exists('customizeFooterTemplate', $decoded);
	}

	private function toBool(mixed $value, bool $default): bool {
		if (is_bool($value)) {
			return $value;
		}

		if (is_int($value)) {
			return $value === 1;
		}

		if (is_string($value)) {
			$trimmed = trim($value);
			if ($trimmed === '') {
				return $default;
			}

			return in_array(strtolower($trimmed), ['1', 'true', 'yes', 'on'], true);
		}

		return $default;
	}

	private function migrateWorkerConfig(): void {
		$legacyConsolidatedKey = 'policy.worker_config.system';

		// If canonical key already exists, just clean up stale legacy keys.
		$existingCanonical = $this->readLegacyString(WorkerConfigPolicy::SYSTEM_APP_CONFIG_KEY);
		if ($existingCanonical !== null && trim($existingCanonical) !== '') {
			$this->deleteLegacyWorkerKeys();
			$this->appConfig->deleteKey(Application::APP_ID, $legacyConsolidatedKey);
			return;
		}

		// Backward compatibility for environments where a previous migration wrote
		// to a non-canonical key.
		$existingLegacyConsolidated = $this->readLegacyString($legacyConsolidatedKey);
		if ($existingLegacyConsolidated !== null && trim($existingLegacyConsolidated) !== '') {
			$this->deleteLegacyWorkerKeys();
			$this->appConfig->setValueString(
				Application::APP_ID,
				WorkerConfigPolicy::SYSTEM_APP_CONFIG_KEY,
				$existingLegacyConsolidated,
			);
			$this->appConfig->deleteKey(Application::APP_ID, $legacyConsolidatedKey);
			return;
		}

		if ($existingLegacyConsolidated !== null) {
			$this->appConfig->deleteKey(Application::APP_ID, $legacyConsolidatedKey);
		}

		$workerType = $this->readLegacyString('worker_type');
		$parallelWorkers = $this->readLegacyString('parallel_workers');

		// Nothing to migrate
		if ($workerType === null && $parallelWorkers === null) {
			return;
		}

		// Normalize values according to WorkerConfigPolicy logic
		$normalizedWorkerType = $this->normalizeWorkerType($workerType);
		$normalizedParallelWorkers = $this->normalizeParallelWorkers($parallelWorkers);

		$value = [
			'worker_type' => $normalizedWorkerType,
			'parallel_workers' => $normalizedParallelWorkers,
		];

		$encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

		$this->deleteLegacyWorkerKeys();
		$this->appConfig->setValueString(Application::APP_ID, WorkerConfigPolicy::SYSTEM_APP_CONFIG_KEY, $encoded);
	}

	private function normalizeWorkerType(?string $value): string {
		if ($value === null) {
			return 'local';
		}

		$trimmed = strtolower(trim($value));
		return in_array($trimmed, ['local', 'external'], true) ? $trimmed : 'local';
	}

	private function normalizeParallelWorkers(?string $value): int {
		if ($value === null) {
			return 4;
		}

		if (!is_numeric($value)) {
			return 4;
		}

		$parsed = (int)$value;
		return max(1, min(32, $parsed));
	}

	private function deleteLegacyWorkerKeys(): void {
		$this->appConfig->deleteKey(Application::APP_ID, 'worker_type');
		$this->appConfig->deleteKey(Application::APP_ID, 'parallel_workers');
	}

	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		return null;
	}
}
