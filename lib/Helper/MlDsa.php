<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Helper;

use OCA\UserOIDC\Vendor\Firebase\JWT\JWT;
use OCA\UserOIDC\Vendor\Firebase\JWT\Key;
use UnexpectedValueException;

/**
 * ML-DSA-65 (FIPS 204) signatures in JOSE as specified by RFC 9964: the public key is a JWK
 * with the key type "AKP" and the raw key in "pub", the JWS signature is ML-DSA.Sign with an
 * empty context string.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9964
 */
class MlDsa {
	public const ALG = 'ML-DSA-65';
	public const KTY = 'AKP';

	private const PUBLIC_KEY_LENGTH = 1952;
	/** DER header of a SubjectPublicKeyInfo for id-ml-dsa-65 (OID 2.16.840.1.101.3.4.3.18) */
	private const SPKI_HEADER = '308207b2300b0609608648016503040312038207a100';

	/**
	 * ML-DSA needs OpenSSL 3.5 or later, and PHP 8.4 or later, where openssl_verify()
	 * accepts algorithm 0 (no digest).
	 */
	public static function isSupported(): bool {
		return PHP_VERSION_ID >= 80400 && OPENSSL_VERSION_NUMBER >= 0x30500000;
	}

	/**
	 * Returns the ML-DSA-65 keys of a JWKS, indexed by kid, for JWT::decode().
	 *
	 * @return array<string, Key>
	 * @throws UnexpectedValueException
	 */
	public static function parseKeySet(array $jwks): array {
		if (!self::isSupported()) {
			throw new UnexpectedValueException('ML-DSA-65 needs PHP 8.4 or later and OpenSSL 3.5 or later');
		}
		/** @psalm-suppress InvalidPropertyAssignmentValue JWT passes 0 on to openssl_verify(), where it means no digest */
		JWT::$supported_algs[self::ALG] = ['openssl', 0];

		$keys = [];
		foreach ($jwks['keys'] ?? [] as $index => $jwk) {
			if (($jwk['kty'] ?? null) === self::KTY) {
				$keys[(string)($jwk['kid'] ?? $index)] = self::parseKey($jwk);
			}
		}
		if ($keys === []) {
			throw new UnexpectedValueException('No ML-DSA-65 key found in the JWKS');
		}
		return $keys;
	}

	/**
	 * @throws UnexpectedValueException
	 */
	private static function parseKey(array $jwk): Key {
		if (($jwk['alg'] ?? null) !== self::ALG) {
			throw new UnexpectedValueException('AKP key is not an ML-DSA-65 key');
		}
		if (isset($jwk['priv'])) {
			throw new UnexpectedValueException('ML-DSA-65 private keys are not accepted');
		}
		$publicKey = is_string($jwk['pub'] ?? null) ? JWT::urlsafeB64Decode($jwk['pub']) : '';
		if (strlen($publicKey) !== self::PUBLIC_KEY_LENGTH) {
			throw new UnexpectedValueException('Invalid ML-DSA-65 public key');
		}
		$pem = "-----BEGIN PUBLIC KEY-----\n"
			. chunk_split(base64_encode(hex2bin(self::SPKI_HEADER) . $publicKey), 64, "\n")
			. "-----END PUBLIC KEY-----\n";
		$key = openssl_pkey_get_public($pem);
		if ($key === false) {
			throw new UnexpectedValueException('OpenSSL could not load the ML-DSA-65 public key');
		}
		return new Key($key, self::ALG);
	}
}
