<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service\Signing\External;

use OCA\Libresign\Service\Signing\External\SessionState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionStateTest extends TestCase {
	/** @return array<string, array{string, string, bool}> */
	public static function transitions(): array {
		return [
			'preparing -> interaction' => ['preparing', 'interaction_required', true],
			'preparing -> ready' => ['preparing', 'ready_to_sign', true],
			'authorization async' => ['authorization_pending', 'ready_to_sign', true],
			'ready -> signing' => ['ready_to_sign', 'signing_pending', true],
			'signing -> uncertain' => ['signing_pending', 'uncertain', true],
			'uncertain -> signature' => ['uncertain', 'signature_received', true],
			'uncertain cannot auto retry' => ['uncertain', 'ready_to_sign', false],
			'pending cannot return ready' => ['signing_pending', 'ready_to_sign', false],
			'pending cannot complete without signature' => ['signing_pending', 'completed', false],
			'signature -> completing' => ['signature_received', 'completing', true],
			'completing -> complete' => ['completing', 'completed', true],
			'publication cannot restart through uncertain' => ['completing', 'uncertain', false],
			'received signature remains recoverable after expiry' => ['signature_received', 'expired', false],
			'prepared session can expire before submission' => ['ready_to_sign', 'expired', true],
			'uncertain submission cannot expire' => ['uncertain', 'expired', false],
			'publication in progress cannot expire' => ['completing', 'expired', false],
			'completed is terminal' => ['completed', 'signing_pending', false],
			'expired is terminal' => ['expired', 'preparing', false],
			'failure is terminal' => ['failed', 'ready_to_sign', false],
			'rejection is terminal' => ['rejected', 'ready_to_sign', false],
			'no self-transition' => ['ready_to_sign', 'ready_to_sign', false],
		];
	}

	#[DataProvider('transitions')]
	public function testExplicitTransitionMatrix(string $from, string $to, bool $allowed): void {
		$this->assertSame($allowed, SessionState::from($from)->allows(SessionState::from($to)));
	}

	/** @return array<string, array{string, bool}> */
	public static function signerHolds(): array {
		return [
			'preparing' => ['preparing', false],
			'ready to sign' => ['ready_to_sign', false],
			'interaction required' => ['interaction_required', true],
			'authorization pending' => ['authorization_pending', true],
			'signing pending' => ['signing_pending', true],
			'uncertain' => ['uncertain', true],
			'signature received' => ['signature_received', true],
			'completing' => ['completing', true],
			'failed after submission' => ['failed', true],
			'completed' => ['completed', false],
			'expired' => ['expired', false],
			'rejected' => ['rejected', false],
		];
	}

	#[DataProvider('signerHolds')]
	public function testOnlyASubmittedSignatureHoldsTheSigner(string $state, bool $holds): void {
		$this->assertSame($holds, SessionState::from($state)->holdsTheSigner());
	}
}
