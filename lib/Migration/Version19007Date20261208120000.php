<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version19007Date20261208120000 extends SimpleMigrationStep {
	/** @param Closure(): ISchemaWrapper $schemaClosure */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('libresign_signing_integration')) {
			throw new \LogicException('External signing integrations migration 19006 must run first');
		}

		$changed = false;
		if (!$schema->hasTable('libresign_ext_sign_session')) {
			$table = $schema->createTable('libresign_ext_sign_session');
			$table->addColumn('id', ColumnType::Integer, ['autoincrement' => true, 'unsigned' => true, 'notnull' => true, 'comment' => 'Database primary key']);
			$table->addColumn('public_id', ColumnType::String, ['length' => 32, 'notnull' => true, 'comment' => 'Non-secret public session identifier']);
			$table->addColumn('attempt_key', ColumnType::String, ['length' => 64, 'notnull' => true, 'comment' => 'Server-side idempotency key digest for the authorized attempt']);
			$table->addColumn('signer_slot', ColumnType::String, ['length' => 64, 'notnull' => true, 'comment' => 'Unique actor and SignRequest slot preventing duplicate session creation']);
			$table->addColumn('actor_id', ColumnType::String, ['length' => 255, 'notnull' => true, 'comment' => 'Authorized signing actor identifier']);
			$table->addColumn('sign_request_id', ColumnType::Bigint, ['notnull' => true, 'comment' => 'Authoritative LibreSign SignRequest identifier']);
			$table->addColumn('active_request_id', ColumnType::Bigint, ['notnull' => false, 'comment' => 'Exclusive active SignRequest slot; null for released historical sessions']);
			$table->addColumn('signing_profile', ColumnType::String, ['length' => 32, 'notnull' => true, 'comment' => 'Signature profile requested for the prepared document']);
			$table->addColumn('integration_id', ColumnType::String, ['length' => 32, 'notnull' => true, 'comment' => 'Configured integration public identifier']);
			$table->addColumn('integration_revision', ColumnType::Integer, ['notnull' => true, 'comment' => 'Pinned integration configuration revision']);
			$table->addColumn('credential_id', ColumnType::String, ['length' => 255, 'notnull' => true, 'comment' => 'Selected external signing credential identifier']);
			$table->addColumn('certificate_sha256', ColumnType::String, ['length' => 64, 'notnull' => true, 'comment' => 'SHA-256 fingerprint of pinned expected X.509 certificate']);
			$table->addColumn('document_revision', ColumnType::String, ['length' => 128, 'notnull' => true, 'comment' => 'Trusted document revision identifier']);
			$table->addColumn('document_sha256', ColumnType::String, ['length' => 64, 'notnull' => true, 'comment' => 'SHA-256 fingerprint of exact input PDF bytes']);
			$table->addColumn('payload_version', ColumnType::Smallint, ['notnull' => true, 'default' => 1, 'comment' => 'Version of encrypted preparation envelope']);
			$table->addColumn('prepared_enc', ColumnType::Text, ['length' => 16777215, 'notnull' => false, 'comment' => 'Encrypted exact SignerPHP cryptographic payload and opaque preparation']);
			$table->addColumn('signature_enc', ColumnType::Text, ['length' => 16777215, 'notnull' => false, 'comment' => 'Encrypted external signature bytes awaiting publication']);
			$table->addColumn('status', ColumnType::String, ['length' => 32, 'notnull' => true, 'comment' => 'Explicit durable signing state']);
			$table->addColumn('revision', ColumnType::Integer, ['notnull' => true, 'default' => 1, 'comment' => 'Compare-and-swap session revision']);
			$table->addColumn('expires_at', ColumnType::Datetime, ['notnull' => true, 'comment' => 'UTC session expiration timestamp']);
			$table->addColumn('created_at', ColumnType::Datetime, ['notnull' => true, 'comment' => 'UTC creation timestamp']);
			$table->addColumn('updated_at', ColumnType::Datetime, ['notnull' => true, 'comment' => 'UTC last mutation timestamp']);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['public_id'], 'ls_ext_ss_public_uidx');
			$table->addUniqueIndex(['attempt_key'], 'ls_ext_ss_attempt_uidx');
			$table->addUniqueIndex(['signer_slot'], 'ls_ext_ss_slot_uidx');
			$table->addUniqueIndex(['active_request_id'], 'ls_ext_ss_active_req_uidx');
			$table->addIndex(['actor_id', 'sign_request_id'], 'ls_ext_ss_actor_req_idx');
			$table->addIndex(['status', 'expires_at'], 'ls_ext_ss_expiry_idx');
			$changed = true;
		}
		if (!$schema->hasTable('libresign_ext_sign_private')) {
			$table = $schema->createTable('libresign_ext_sign_private');
			$table->addColumn('session_id', ColumnType::String, ['length' => 32, 'notnull' => true, 'comment' => 'Non-secret public session reference']);
			$table->addColumn('secrets_enc', ColumnType::Text, ['length' => 16777215, 'notnull' => false, 'comment' => 'Encrypted protocol continuation data and authorization tokens']);
			$table->setPrimaryKey(['session_id']);
			$changed = true;
		}
		if (!$schema->hasTable('libresign_ext_sign_audit')) {
			$table = $schema->createTable('libresign_ext_sign_audit');
			$table->addColumn('id', ColumnType::Integer, ['autoincrement' => true, 'unsigned' => true, 'notnull' => true, 'comment' => 'Database primary key']);
			$table->addColumn('session_id', ColumnType::String, ['length' => 32, 'notnull' => true, 'comment' => 'Non-secret public session reference']);
			$table->addColumn('event', ColumnType::String, ['length' => 32, 'notnull' => true, 'comment' => 'Redacted audit event code']);
			$table->addColumn('actor_id', ColumnType::String, ['length' => 255, 'notnull' => true, 'comment' => 'Authorized signing actor identifier']);
			$table->addColumn('created_at', ColumnType::Datetime, ['notnull' => true, 'comment' => 'UTC creation timestamp']);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['session_id', 'id'], 'ls_ext_ss_audit_idx');
			$changed = true;
		}
		if (!$schema->hasTable('libresign_ext_sign_attempt')) {
			$table = $schema->createTable('libresign_ext_sign_attempt');
			$table->addColumn('id', ColumnType::Integer, ['autoincrement' => true, 'unsigned' => true, 'notnull' => true, 'comment' => 'Attempt ledger primary key']);
			$table->addColumn('session_id', ColumnType::String, ['length' => 32, 'notnull' => true, 'comment' => 'Session claiming this external cryptographic operation']);
			$table->addColumn('operation_id', ColumnType::String, ['length' => 32, 'notnull' => true, 'comment' => 'Unique local cryptographic submission identifier']);
			$table->addColumn('status', ColumnType::String, ['length' => 32, 'notnull' => true, 'comment' => 'Durable outcome classification of submission']);
			$table->addColumn('created_at', ColumnType::Datetime, ['notnull' => true, 'comment' => 'UTC submission reservation time']);
			$table->addColumn('updated_at', ColumnType::Datetime, ['notnull' => true, 'comment' => 'UTC last attempt outcome change']);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['session_id'], 'ls_ext_ss_one_sign_uidx');
			$table->addUniqueIndex(['operation_id'], 'ls_ext_ss_op_uidx');
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
