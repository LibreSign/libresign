<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Handler\SignEngine\JSignPdf;

use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\SignatureHashAlgorithm\SignatureHashAlgorithmPolicy;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicy;
use OCA\Libresign\Service\Policy\Provider\Tsa\TsaPolicyValue;

/**
 * Resolves which hash algorithm JSignPdf has to use.
 *
 * The signature and the timestamp have independent policies, and JSignPdf
 * spells their algorithms differently: each one needs its own method here.
 */
class HashAlgorithmResolver {
	private const string DEFAULT_ALGORITHM = 'SHA256';
	/** @var string[] */
	private const array SUPPORTED_ALGORITHMS = ['SHA1', 'SHA256', 'SHA384', 'SHA512', 'RIPEMD160'];

	public function __construct(
		private PolicyService $policyService,
	) {
	}

	/**
	 * Algorithm of the signature, exactly as chosen in the policy.
	 *
	 * JSignPdf accepts every algorithm in any PDF version when it appends the
	 * signature, so the document is never a reason to sign with another one.
	 */
	public function forSignature(): string {
		$algorithm = (string)$this->policyService->resolve(SignatureHashAlgorithmPolicy::KEY)->getEffectiveValue();

		return in_array($algorithm, self::SUPPORTED_ALGORITHMS, true) ? $algorithm : self::DEFAULT_ALGORITHM;
	}

	/**
	 * Algorithm of the timestamp query, taken from the TSA policy.
	 *
	 * It is never derived from the signature: that one can be SHA1, which the
	 * authorities reject, as reported in #8145.
	 */
	public function forTsa(): string {
		$tsaSettings = TsaPolicyValue::decode($this->policyService->resolve(TsaPolicy::KEY)->getEffectiveValue());

		// JSignPdf spells the TSA algorithm with a hyphen, unlike --hash-algorithm.
		return match ($tsaSettings['hash_algorithm']) {
			'SHA384' => 'SHA-384',
			'SHA512' => 'SHA-512',
			default => 'SHA-256',
		};
	}
}
