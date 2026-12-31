<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use OCA\UserOIDC\Db\Provider;
use OCA\UserOIDC\Helper\HttpClientHelper;
use OCA\UserOIDC\Helper\MlDsa;
use OCA\UserOIDC\Service\DiscoveryService;
use OCA\UserOIDC\Service\ProviderService;
use OCA\UserOIDC\Vendor\Firebase\JWT\JWT;
use OCA\UserOIDC\Vendor\Firebase\JWT\SignatureInvalidException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICacheFactory;
use OCP\IConfig;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DiscoveryServiceTest extends TestCase {

	/** @var MockObject|LoggerInterface */
	private $logger;
	/** @var HttpClientHelper|MockObject */
	private $clientHelper;
	/** @var ProviderService|MockObject */
	private $providerService;
	/** @var IConfig|MockObject */
	private $config;
	/** @var ICacheFactory|MockObject */
	private $cacheFactory;
	/** @var ITimeFactory|MockObject */
	private $timeFactory;
	/** @var DiscoveryService */
	private $discoveryService;

	public function setUp(): void {
		parent::setUp();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->clientHelper = $this->createMock(HttpClientHelper::class);
		$this->providerService = $this->createMock(ProviderService::class);
		$this->config = $this->createMock(IConfig::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->discoveryService = new DiscoveryService($this->logger, $this->clientHelper, $this->providerService, $this->config, $this->timeFactory, $this->cacheFactory);
	}

	/**
	 * Test that fixJwksAlg filters out keys with unsupported key types.
	 * This prevents Firebase JWT from crashing on P-521 or OKP keys.
	 * See https://github.com/firebase/php-jwt/issues/561
	 */
	public function testFixJwksAlgFiltersUnsupportedKeyTypes() {
		// Build a fake JWT with RS256 alg and a known kid
		$header = json_encode(['alg' => 'RS256', 'kid' => 'rsa-key-1', 'typ' => 'JWT']);
		$payload = json_encode(['sub' => '1234']);
		$fakeJwt = rtrim(strtr(base64_encode($header), '+/', '-_'), '=')
			. '.' . rtrim(strtr(base64_encode($payload), '+/', '-_'), '=')
			. '.fake-signature';

		// JWKS with mixed key types: RSA (matching), EC P-521, and OKP
		$jwks = [
			'keys' => [
				[
					'kty' => 'EC',
					'crv' => 'P-521',
					'kid' => 'ec-p521-key',
					'use' => 'sig',
					'x' => 'AekpBQ8ST8a8VcfVOTNl353vSrDCLL-Jmn1TZOFz5EhU',
					'y' => 'ADSmRA43Z1DSNx_RvcLI87cdL07l6jQyyBXMoxVg_l2T',
				],
				[
					'kty' => 'RSA',
					'kid' => 'rsa-key-1',
					'use' => 'sig',
					'n' => str_repeat('A', 342), // Fake 2048-bit modulus (256 bytes base64)
					'e' => 'AQAB',
				],
				[
					'kty' => 'OKP',
					'crv' => 'Ed25519',
					'kid' => 'okp-key',
					'use' => 'sig',
					'x' => 'some-value',
				],
			],
		];

		// Mock config to disable key strength validation (we use fake key material)
		$this->config->method('getSystemValue')
			->with('user_oidc', [])
			->willReturn(['validate_jwk_strength' => false]);

		$result = $this->discoveryService->fixJwksAlg($jwks, $fakeJwt);

		// Only the RSA key should remain
		Assert::assertCount(1, $result['keys']);
		Assert::assertEquals('RSA', $result['keys'][0]['kty']);
		Assert::assertEquals('rsa-key-1', $result['keys'][0]['kid']);
		Assert::assertEquals('RS256', $result['keys'][0]['alg']);
	}

	/**
	 * Test that fixJwksAlg works with EC keys when JWT uses ES256.
	 */
	public function testFixJwksAlgKeepsCompatibleEcKeys() {
		$header = json_encode(['alg' => 'ES256', 'kid' => 'ec-key-1', 'typ' => 'JWT']);
		$payload = json_encode(['sub' => '1234']);
		$fakeJwt = rtrim(strtr(base64_encode($header), '+/', '-_'), '=')
			. '.' . rtrim(strtr(base64_encode($payload), '+/', '-_'), '=')
			. '.fake-signature';

		$jwks = [
			'keys' => [
				[
					'kty' => 'RSA',
					'kid' => 'rsa-key-1',
					'use' => 'sig',
					'n' => str_repeat('A', 342),
					'e' => 'AQAB',
				],
				[
					'kty' => 'EC',
					'crv' => 'P-256',
					'kid' => 'ec-key-1',
					'use' => 'sig',
					'x' => 'AekpBQ8ST8a8VcfVOTNl353vSrDCLL-Jmn1TZOFz5EhU',
					'y' => 'ADSmRA43Z1DSNx_RvcLI87cdL07l6jQyyBXMoxVg_l2T',
				],
				[
					'kty' => 'EC',
					'crv' => 'P-521',
					'kid' => 'ec-p521-key',
					'use' => 'sig',
					'x' => 'AekpBQ8ST8a8VcfVOTNl353vSrDCLL-Jmn1TZOFz5EhU',
					'y' => 'ADSmRA43Z1DSNx_RvcLI87cdL07l6jQyyBXMoxVg_l2T',
				],
			],
		];

		$this->config->method('getSystemValue')
			->with('user_oidc', [])
			->willReturn(['validate_jwk_strength' => false]);

		$result = $this->discoveryService->fixJwksAlg($jwks, $fakeJwt);

		// Both EC keys should remain (same kty), RSA filtered out
		Assert::assertCount(2, $result['keys']);
		Assert::assertEquals('EC', $result['keys'][0]['kty']);
		Assert::assertEquals('ec-key-1', $result['keys'][0]['kid']);
		Assert::assertEquals('EC', $result['keys'][1]['kty']);
	}

	private const RSA_JWK = ['kty' => 'RSA', 'alg' => 'RS256', 'kid' => 'rsa-key', 'use' => 'sig', 'n' => 'AAAA', 'e' => 'AQAB'];

	/** PKCS#8 header of an ML-DSA-65 private key that holds only the 32 byte seed */
	private const ML_DSA_65_SEED_HEADER = '3034020100300b060960864801650304031204228020';

	private function requireMlDsa(): void {
		if (!MlDsa::isSupported()) {
			$this->markTestSkipped('ML-DSA-65 needs PHP 8.4+ and OpenSSL 3.5+');
		}
	}

	/**
	 * Public key, a token signed by OpenSSL, and the same token signed with the context string "nextcloud"
	 *
	 * @return array{jwk: array, jwt: string, jwtSignedWithContext: string}
	 */
	private static function mlDsaFixture(): array {
		return json_decode(file_get_contents(__DIR__ . '/fixtures/ml-dsa-65-jws.json'), true, flags: JSON_THROW_ON_ERROR);
	}

	/**
	 * @return array{0: OpenSSLAsymmetricKey, 1: array} private key and public JWK
	 */
	private static function createMlDsaKeyPair(string $kid): array {
		$der = hex2bin(self::ML_DSA_65_SEED_HEADER) . random_bytes(32);
		$privateKey = openssl_pkey_get_private("-----BEGIN PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PRIVATE KEY-----\n");
		$spki = base64_decode(preg_replace('/-----[A-Z ]+-----|\s/', '', openssl_pkey_get_details($privateKey)['key']));
		$jwk = ['kty' => 'AKP', 'alg' => 'ML-DSA-65', 'kid' => $kid, 'use' => 'sig', 'pub' => JWT::urlsafeB64Encode(substr($spki, 22))];
		return [$privateKey, $jwk];
	}

	private static function signMlDsa(array $header, array $payload, OpenSSLAsymmetricKey $privateKey): string {
		$input = JWT::urlsafeB64Encode(json_encode($header)) . '.' . JWT::urlsafeB64Encode(json_encode($payload));
		openssl_sign($input, $signature, $privateKey, 0);
		return $input . '.' . JWT::urlsafeB64Encode($signature);
	}

	private static function unsignedJwt(array $header): string {
		return JWT::urlsafeB64Encode(json_encode($header)) . '.' . JWT::urlsafeB64Encode('{"sub":"alice"}') . '.c2ln';
	}

	private function obtainJwkFromCache(array $jwks, string $jwt): array {
		$this->config->method('getSystemValue')->with('user_oidc', [])->willReturn([]);
		$this->timeFactory->method('getTime')->willReturn(1000);
		$this->providerService->method('getSetting')->willReturnCallback(
			fn (int $providerId, string $key): string => $key === ProviderService::SETTING_JWKS_CACHE ? json_encode($jwks) : '1000',
		);
		$provider = new Provider();
		$provider->setId(1);
		return $this->discoveryService->obtainJWK($provider, $jwt);
	}

	public function testRs256TokenWithAkpAndUnknownKeysInJwks(): void {
		$rsaKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		openssl_pkey_export($rsaKey, $rsaPrivateKey);
		$rsa = openssl_pkey_get_details($rsaKey)['rsa'];
		$jwks = ['keys' => [
			self::mlDsaFixture()['jwk'],
			['kty' => 'XYZ', 'kid' => 'unknown-key'],
			['kty' => 'RSA', 'kid' => 'rsa-key', 'use' => 'sig', 'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])],
		]];
		$jwt = JWT::encode(['sub' => 'alice'], $rsaPrivateKey, 'RS256', 'rsa-key');

		$keys = $this->obtainJwkFromCache($jwks, $jwt);

		Assert::assertSame(['rsa-key'], array_keys($keys));
		Assert::assertSame('alice', JWT::decode($jwt, $keys)->sub);
	}

	public function testMlDsa65Token(): void {
		$this->requireMlDsa();
		[$privateKey, $jwk] = self::createMlDsaKeyPair('pq-key');
		$jwt = self::signMlDsa(['alg' => 'ML-DSA-65', 'kid' => 'pq-key', 'typ' => 'JWT'], ['sub' => 'alice', 'exp' => time() + 300], $privateKey);

		$keys = $this->obtainJwkFromCache(['keys' => [self::RSA_JWK, $jwk]], $jwt);

		Assert::assertSame(['pq-key'], array_keys($keys));
		Assert::assertSame('alice', JWT::decode($jwt, $keys)->sub);
	}

	public function testMlDsa65KnownAnswerVector(): void {
		$this->requireMlDsa();
		$fixture = self::mlDsaFixture();

		$keys = $this->obtainJwkFromCache(['keys' => [$fixture['jwk']]], $fixture['jwt']);

		Assert::assertSame('alice', JWT::decode($fixture['jwt'], $keys)->sub);
	}

	public function testMlDsa65WithoutPlatformSupport(): void {
		if (MlDsa::isSupported()) {
			$this->markTestSkipped('ML-DSA-65 is supported on this platform');
		}
		$fixture = self::mlDsaFixture();

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('ML-DSA-65 needs PHP 8.4 or later and OpenSSL 3.5 or later');
		$this->obtainJwkFromCache(['keys' => [$fixture['jwk']]], $fixture['jwt']);
	}

	public function testMlDsa65RejectsTamperedPayload(): void {
		$this->requireMlDsa();
		$fixture = self::mlDsaFixture();
		[$header, , $signature] = explode('.', $fixture['jwt']);
		$jwt = $header . '.' . JWT::urlsafeB64Encode('{"iss":"https://idp.example.org","sub":"mallory","aud":"nextcloud","iat":1766102400}') . '.' . $signature;
		$keys = $this->obtainJwkFromCache(['keys' => [$fixture['jwk']]], $jwt);

		$this->expectException(SignatureInvalidException::class);
		JWT::decode($jwt, $keys);
	}

	public function testMlDsa65RejectsSignatureWithContext(): void {
		$this->requireMlDsa();
		$fixture = self::mlDsaFixture();
		$keys = $this->obtainJwkFromCache(['keys' => [$fixture['jwk']]], $fixture['jwtSignedWithContext']);

		$this->expectException(SignatureInvalidException::class);
		JWT::decode($fixture['jwtSignedWithContext'], $keys);
	}

	public function testMlDsa65RejectsOtherKey(): void {
		$this->requireMlDsa();
		$fixture = self::mlDsaFixture();
		[, $otherJwk] = self::createMlDsaKeyPair($fixture['jwk']['kid']);
		$keys = $this->obtainJwkFromCache(['keys' => [$otherJwk]], $fixture['jwt']);

		$this->expectException(SignatureInvalidException::class);
		JWT::decode($fixture['jwt'], $keys);
	}

	public static function algorithmConfusionProvider(): array {
		$akp = self::mlDsaFixture()['jwk'];
		$unsupported = 'Unsupported JWT alg';
		$noKey = 'No matching key found in JWKS';
		return [
			'alg none' => [['alg' => 'none'], [$akp, self::RSA_JWK], $unsupported],
			'HS256 with the RSA key' => [['alg' => 'HS256', 'kid' => 'rsa-key'], [$akp, self::RSA_JWK], $unsupported],
			'RS256 with the ML-DSA key' => [['alg' => 'RS256', 'kid' => $akp['kid']], [$akp, self::RSA_JWK], $noKey],
			'ML-DSA-65 with the RSA key' => [['alg' => 'ML-DSA-65', 'kid' => 'rsa-key'], [$akp, self::RSA_JWK], $noKey],
			'ML-DSA-65 with an ML-DSA-44 key' => [['alg' => 'ML-DSA-65', 'kid' => $akp['kid']], [array_merge($akp, ['alg' => 'ML-DSA-44'])], $noKey],
			'ML-DSA-65 with an AKP key without alg' => [['alg' => 'ML-DSA-65', 'kid' => $akp['kid']], [array_diff_key($akp, ['alg' => true])], $noKey],
			'ML-DSA-65 with an unknown kid' => [['alg' => 'ML-DSA-65', 'kid' => 'other-key'], [$akp], $noKey],
		];
	}

	#[DataProvider('algorithmConfusionProvider')]
	public function testFixJwksAlgRejectsAlgorithmConfusion(array $header, array $keys, string $message): void {
		// the fake RSA key is too short for the strength check
		$this->config->method('getSystemValue')->with('user_oidc', [])->willReturn(['validate_jwk_strength' => false]);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage($message);
		$this->discoveryService->fixJwksAlg(['keys' => $keys], self::unsignedJwt($header));
	}

	public static function invalidMlDsaKeyProvider(): array {
		$akp = self::mlDsaFixture()['jwk'];
		return [
			'ML-DSA-44 sized public key' => [array_merge($akp, ['pub' => JWT::urlsafeB64Encode(str_repeat("\x01", 1312))]), 'Invalid ML-DSA-65 public key'],
			'missing public key' => [array_diff_key($akp, ['pub' => true]), 'Invalid ML-DSA-65 public key'],
			'private key' => [array_merge($akp, ['priv' => JWT::urlsafeB64Encode(str_repeat("\x01", 32))]), 'private keys are not accepted'],
		];
	}

	#[DataProvider('invalidMlDsaKeyProvider')]
	public function testInvalidMlDsaKeyIsRejected(array $jwk, string $message): void {
		$this->requireMlDsa();

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage($message);
		$this->obtainJwkFromCache(['keys' => [$jwk]], self::unsignedJwt(['alg' => 'ML-DSA-65', 'kid' => $jwk['kid']]));
	}

	public static function tokenEndpointAuthMethodProvider(): array {
		return [
			'no discovery value, no config' => [[], null, 'client_secret_basic'],
			'no discovery value, config post' => [[], 'client_secret_post', 'client_secret_post'],
			'no discovery value, invalid config' => [[], 'private_key_jwt', 'client_secret_basic'],
			'both supported, no config' => [['client_secret_post', 'client_secret_basic'], null, 'client_secret_basic'],
			'both supported, config post' => [['client_secret_basic', 'client_secret_post'], 'client_secret_post', 'client_secret_post'],
			'only post supported, config basic' => [['client_secret_post'], 'client_secret_basic', 'client_secret_post'],
			'only post supported, no config' => [['client_secret_post'], null, 'client_secret_post'],
			'only basic supported, config post' => [['client_secret_basic'], 'client_secret_post', 'client_secret_basic'],
			'none supported, no config' => [['private_key_jwt'], null, 'client_secret_basic'],
			'none supported, config post' => [['private_key_jwt'], 'client_secret_post', 'client_secret_post'],
		];
	}

	#[DataProvider('tokenEndpointAuthMethodProvider')]
	public function testGetTokenEndpointAuthMethod(array $supportedMethods, ?string $configuredMethod, string $expected): void {
		$this->config->method('getSystemValue')
			->with('user_oidc', [])
			->willReturn($configuredMethod === null ? [] : ['default_token_endpoint_auth_method' => $configuredMethod]);

		$discovery = $supportedMethods === [] ? [] : ['token_endpoint_auth_methods_supported' => $supportedMethods];
		Assert::assertSame($expected, $this->discoveryService->getTokenEndpointAuthMethod($discovery));
	}

	public function testBuildAuthorizationUrl() {
		$xss1 = '\'"http-equiv=><svg/onload=alert(1)>';
		$cleanedXss1 = '&#039;&quot;http-equiv=&gt;&lt;svg/onload=alert(1)&gt;';
		$cleanAuthorizationEndpoint = 'https://test.org:9999/path1/path2';
		$stringQueryParams = 'param1=value1&param2=value2';
		$extraParams = [
			'extraParam1' => 'extraValue1',
			'extraParam2' => 'extraValue2',
		];
		$stringExtraParams = 'extraParam1=extraValue1&extraParam2=extraValue2';

		$extraParamsWithXssValue = [
			'extraParam1' => $xss1,
		];
		$extraParamsWithXssKey = [
			$xss1 => 'extraValue1',
		];

		$testValues = [
			[
				'authorization_endpoint' => $cleanAuthorizationEndpoint,
				'extra_params' => [],
				'expected_result' => $cleanAuthorizationEndpoint,
			],
			[
				'authorization_endpoint' => $cleanAuthorizationEndpoint . $xss1,
				'extra_params' => [],
				'expected_result' => $cleanAuthorizationEndpoint . $cleanedXss1,
			],
			[
				'authorization_endpoint' => $cleanAuthorizationEndpoint . '?' . $stringQueryParams,
				'extra_params' => [],
				'expected_result' => $cleanAuthorizationEndpoint . '?' . $stringQueryParams,
			],
			[
				'authorization_endpoint' => $cleanAuthorizationEndpoint,
				'extra_params' => $extraParams,
				'expected_result' => $cleanAuthorizationEndpoint . '?' . $stringExtraParams,
			],
			[
				'authorization_endpoint' => $cleanAuthorizationEndpoint . '?' . $stringQueryParams,
				'extra_params' => $extraParams,
				'expected_result' => $cleanAuthorizationEndpoint . '?' . $stringExtraParams . '&' . $stringQueryParams,
			],
			[
				'authorization_endpoint' => $cleanAuthorizationEndpoint,
				'extra_params' => $extraParamsWithXssKey,
				'expected_result' => $cleanAuthorizationEndpoint . '?' . urlencode($xss1) . '=extraValue1',
			],
			[
				'authorization_endpoint' => $cleanAuthorizationEndpoint,
				'extra_params' => $extraParamsWithXssValue,
				'expected_result' => $cleanAuthorizationEndpoint . '?extraParam1=' . urlencode($xss1),
			],
			[
				'authorization_endpoint' => $cleanAuthorizationEndpoint . '?' . $stringQueryParams,
				'extra_params' => $extraParamsWithXssKey,
				'expected_result' => $cleanAuthorizationEndpoint . '?' . urlencode($xss1) . '=extraValue1' . '&' . $stringQueryParams,
			],
			[
				'authorization_endpoint' => $cleanAuthorizationEndpoint . '?' . $stringQueryParams,
				'extra_params' => $extraParamsWithXssValue,
				'expected_result' => $cleanAuthorizationEndpoint . '?' . 'extraParam1=' . urlencode($xss1) . '&' . $stringQueryParams,
			],
		];

		foreach ($testValues as $test) {
			Assert::assertEquals(
				$test['expected_result'],
				$this->discoveryService->buildAuthorizationUrl($test['authorization_endpoint'], $test['extra_params'])
			);
		}
	}
}
