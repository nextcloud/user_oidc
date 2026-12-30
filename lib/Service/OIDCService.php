<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\UserOIDC\Service;

use OCA\UserOIDC\Db\Provider;
use OCA\UserOIDC\Exception\ClientSecretDecryptionFailedException;
use OCA\UserOIDC\Helper\HttpClientHelper;
use OCA\UserOIDC\Vendor\Firebase\JWT\JWT;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;
use Throwable;

class OIDCService {

	public function __construct(
		private DiscoveryService $discoveryService,
		private LoggerInterface $logger,
		private HttpClientHelper $clientService,
		private ICrypto $crypto,
		private ProviderService $providerService,
		private JwkService $jwkService,
	) {
	}

	/**
	 * Send grant-specific parameters and return the raw token endpoint response.
	 *
	 * @throws ClientSecretDecryptionFailedException
	 */
	public function requestToken(Provider $provider, array $discovery, array $parameters): string {
		$headers = [];
		if ($this->providerService->usesPrivateKeyJwt($provider->getId())) {
			$parameters['client_id'] = $provider->getClientId();
			$parameters['client_assertion_type'] = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
			$parameters['client_assertion'] = $this->jwkService->generateClientAssertion($provider, $discovery['issuer'], $parameters['code'] ?? null);
		} else {
			try {
				$secret = $this->crypto->decrypt($provider->getClientSecret());
			} catch (\Exception $e) {
				throw new ClientSecretDecryptionFailedException('Failed to decrypt OIDC client secret', 0, $e);
			}

			if ($this->discoveryService->getTokenEndpointAuthMethod($discovery) === 'client_secret_basic') {
				// RFC 6749 section 2.3.1: form-encode credentials before base64 encoding.
				$headers = [
					'Authorization' => 'Basic ' . base64_encode(urlencode($provider->getClientId()) . ':' . urlencode($secret)),
					'Content-Type' => 'application/x-www-form-urlencoded',
				];
			} else {
				// The only other method returned by discovery is client_secret_post.
				$parameters['client_id'] = $provider->getClientId();
				$parameters['client_secret'] = $secret;
			}
		}

		return $this->clientService->post($discovery['token_endpoint'], $parameters, $headers);
	}

	public function userinfo(Provider $provider, string $accessToken): array {
		$url = $this->discoveryService->obtainDiscovery($provider)['userinfo_endpoint'] ?? null;
		if ($url === null) {
			return [];
		}

		$this->logger->debug('[UserInfo] Fetching user info endpoint', ['userinfo_url' => $url]);
		$options = [
			'headers' => [
				'Authorization' => 'Bearer ' . $accessToken,
			],
		];

		try {
			$userInfoResponse = $this->clientService->get($url, [], $options);
		} catch (Throwable $e) {
			$this->logger->warning('[UserInfo] Failed to fetch user info endpoint', ['exception' => $e]);
			return [];
		}

		try {
			return json_decode($userInfoResponse, true, 512, JSON_THROW_ON_ERROR);
		} catch (Throwable) {
			$this->logger->debug('[UserInfo] The response is not JSON');
		}

		JWT::$leeway = 60;
		try {
			$jwks = $this->discoveryService->obtainJWK($provider, $userInfoResponse);
			$payload = JWT::decode($userInfoResponse, $jwks);
			$arrayPayload = json_decode(json_encode($payload), true);
			$this->logger->debug('[UserInfo] Decoded the JWT response', ['decoded_userinfo_response' => $arrayPayload]);
			return $arrayPayload;
		} catch (Throwable $e) {
			$this->logger->warning('[UserInfo] Failed to decode the response as a JWT', ['exception' => $e]);
			return [];
		}
	}

	public function introspection(Provider $provider, string $accessToken): array {
		try {
			$providerClientSecret = $this->crypto->decrypt($provider->getClientSecret());
		} catch (\Exception $e) {
			$this->logger->error('Failed to decrypt the client secret', ['exception' => $e]);
			return [];
		}
		$url = $this->discoveryService->obtainDiscovery($provider)['introspection_endpoint'] ?? null;
		if ($url === null) {
			return [];
		}

		$this->logger->debug('Fetching user info endpoint');

		try {
			$body = $this->clientService->post(
				$url,
				['token' => $accessToken],
				[
					'Authorization' => base64_encode($provider->getClientId() . ':' . $providerClientSecret),
				]
			);

			return json_decode($body, true);
		} catch (Throwable $e) {
			return [];
		}
	}
}
