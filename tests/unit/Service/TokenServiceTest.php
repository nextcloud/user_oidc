<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use OC\Authentication\Token\IProvider;
use OCA\UserOIDC\Db\Provider;
use OCA\UserOIDC\Db\ProviderMapper;
use OCA\UserOIDC\Helper\HttpClientHelper;
use OCA\UserOIDC\Model\Token;
use OCA\UserOIDC\Service\DiscoveryService;
use OCA\UserOIDC\Service\JwkService;
use OCA\UserOIDC\Service\OIDCService;
use OCA\UserOIDC\Service\ProviderService;
use OCA\UserOIDC\Service\TokenService;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TokenServiceTest extends TestCase {
	public function testRefreshUsesPrivateKeyJwt(): void {
		$provider = new Provider();
		$provider->setId(1);
		$provider->setClientId('client');
		$provider->setClientSecret('');
		$mapper = $this->createStub(ProviderMapper::class);
		$mapper->method('getProvider')->willReturn($provider);
		$discovery = $this->createStub(DiscoveryService::class);
		$discovery->method('obtainDiscovery')->willReturn([
			'issuer' => 'https://idp.example',
			'token_endpoint' => 'https://idp.example/token',
		]);
		$settings = $this->createStub(ProviderService::class);
		$settings->method('usesPrivateKeyJwt')->willReturn(true);
		$jwk = $this->createStub(JwkService::class);
		$jwk->method('generateClientAssertion')->willReturn('signed');
		$http = $this->createMock(HttpClientHelper::class);
		$http->expects($this->once())->method('post')->with('https://idp.example/token', [
			'grant_type' => 'refresh_token',
			'refresh_token' => 'refresh',
			'client_id' => 'client',
			'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
			'client_assertion' => 'signed',
		])->willReturn('{"access_token":"new","expires_in":60}');

		$clock = $this->createStub(ITimeFactory::class);
		$logger = $this->createStub(LoggerInterface::class);
		$service = new TokenService(
			new OIDCService($discovery, $logger, $http, $this->createStub(ICrypto::class), $settings, $jwk),
			$this->createStub(ISession::class),
			$this->createStub(IUserSession::class),
			$this->createStub(IProvider::class),
			$this->createStub(IConfig::class),
			$this->createStub(IAppConfig::class),
			$logger,
			$this->createStub(IRequest::class),
			$this->createStub(IURLGenerator::class),
			$this->createStub(IEventDispatcher::class),
			$this->createStub(IAppManager::class),
			$discovery,
			$mapper,
			$this->createStub(ILockingProvider::class),
			$clock,
		);
		$token = new Token([
			'provider_id' => 1,
			'access_token' => 'old',
			'expires_in' => 60,
			'refresh_token' => 'refresh',
		], $clock);
		$this->assertSame('new', $service->refresh($token)->getAccessToken());
	}
}
