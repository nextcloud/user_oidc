<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use OCA\UserOIDC\Db\ProviderMapper;
use OCA\UserOIDC\Db\User;
use OCA\UserOIDC\Db\UserMapper;
use OCA\UserOIDC\Service\LocalIdService;
use OCA\UserOIDC\Service\ProviderService;
use OCA\UserOIDC\Service\ProvisioningService;
use OCP\Accounts\IAccount;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\IAccountProperty;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Group\ISubAdmin;
use OCP\Http\Client\IClientService;
use OCP\IAvatarManager;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TestProvisioningBackendUser extends User {
	public function getUserId(): string {
		return '';
	}

	public function setUserId(string $userId): void {
	}

	public function getDisplayName(): string {
		return '';
	}

	public function setDisplayName(string $displayName): void {
	}
}

class ProvisioningServiceTest extends TestCase {
	/** @var ProvisioningService | MockObject */
	private $provisioningService;

	/** @var LocalIdService | MockObject */
	private $idService;

	/** @var ProviderService | MockObject */
	private $providerService;

	/** @var IConfig | MockObject */
	private $config;

	/** @var UserMapper | MockObject */
	private $userMapper;

	/** @var IUserManager | MockObject */
	private $userManager;

	/** @var IGroupManager | MockObject */
	private $groupManager;

	/** @var IEventDispatcher | MockObject */
	private $eventDispatcher;

	/** @var LoggerInterface | MockObject */
	private $logger;

	/** @var IAccountManager | MockObject */
	private $accountManager;

	/** @var IClientService | MockObject */
	private $clientService;

	/** @var IAvatarManager | MockObject */
	private $avatarManager;

	/** @var ISession | MockObject */
	private $session;
	/**
	 * @var IFactory | MockObject
	 */
	private $l10nFactory;

	/** @var ProviderMapper | MockObject */
	private $providerMapper;

	/** @var ICrypto | MockObject */
	private $crypto;

	/** @var ISubAdmin | MockObject */
	private $subAdminManager;

	public function setUp(): void {
		parent::setUp();
		$this->idService = $this->createMock(LocalIdService::class);
		$this->providerService = $this->createMock(ProviderService::class);
		$this->config = $this->createMock(IConfig::class);
		$this->userMapper = $this->createMock(UserMapper::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->accountManager = $this->createMock(IAccountManager::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->avatarManager = $this->createMock(IAvatarManager::class);
		$this->session = $this->createMock(ISession::class);
		$this->l10nFactory = $this->createMock(IFactory::class);
		$this->providerMapper = $this->createMock(ProviderMapper::class);
		$this->crypto = $this->createMock(ICrypto::class);
		$this->subAdminManager = $this->createMock(ISubAdmin::class);

		$this->provisioningService = new ProvisioningService(
			$this->idService,
			$this->providerService,
			$this->userMapper,
			$this->userManager,
			$this->groupManager,
			$this->eventDispatcher,
			$this->logger,
			$this->accountManager,
			$this->clientService,
			$this->avatarManager,
			$this->config,
			$this->session,
			$this->l10nFactory,
			$this->providerMapper,
			$this->crypto,
			$this->subAdminManager,
		);
	}

	public function testProvisionUserAutoProvisioning(): void {
		$user = $this->createMock(IUser::class);
		$email = 'userEmail@email.com';
		$name = 'userName';
		$quota = '1234';
		$userId = 'userId123';
		$providerId = 312;

		$backendUser = $this->getMockBuilder(TestProvisioningBackendUser::class)
			->onlyMethods(['getUserId', 'setUserId', 'getDisplayName', 'setDisplayName'])
			->getMock();
		$backendUser->method('getUserId')
			->willReturn($userId);

		$this->providerService
			->method('getSetting')
			->willReturnMap([
				[$providerId, ProviderService::SETTING_MAPPING_EMAIL, 'email', 'email'],
				[$providerId, ProviderService::SETTING_MAPPING_DISPLAYNAME, 'name', 'name'],
				[$providerId, ProviderService::SETTING_MAPPING_QUOTA, 'quota', 'quota'],
				[$providerId, ProviderService::SETTING_GROUP_PROVISIONING, '0', '0'],
				[$providerId, ProviderService::SETTING_MAPPING_LANGUAGE, 'language', 'language'],
				[$providerId, ProviderService::SETTING_MAPPING_LOCALE, 'locale', 'locale'],
				[$providerId, ProviderService::SETTING_MAPPING_ADDRESS, 'address', 'address'],
				[$providerId, ProviderService::SETTING_MAPPING_STREETADDRESS, 'street_address', 'street_address'],
				[$providerId, ProviderService::SETTING_MAPPING_POSTALCODE, 'postal_code', 'postal_code'],
				[$providerId, ProviderService::SETTING_MAPPING_LOCALITY, 'locality', 'locality'],
				[$providerId, ProviderService::SETTING_MAPPING_REGION, 'region', 'region'],
				[$providerId, ProviderService::SETTING_MAPPING_COUNTRY, 'country', 'country'],
				[$providerId, ProviderService::SETTING_MAPPING_WEBSITE, 'website', 'website'],
				[$providerId, ProviderService::SETTING_MAPPING_AVATAR, 'avatar', 'avatar'],
				[$providerId, ProviderService::SETTING_MAPPING_TWITTER, 'twitter', 'twitter'],
				[$providerId, ProviderService::SETTING_MAPPING_FEDIVERSE, 'fediverse', 'fediverse'],
				[$providerId, ProviderService::SETTING_MAPPING_ORGANISATION, 'organisation', 'organisation'],
				[$providerId, ProviderService::SETTING_MAPPING_ROLE, 'role', 'role'],
				[$providerId, ProviderService::SETTING_MAPPING_HEADLINE, 'headline', 'headline'],
				[$providerId, ProviderService::SETTING_MAPPING_BIOGRAPHY, 'biography', 'biography'],
				[$providerId, ProviderService::SETTING_MAPPING_PHONE, 'phone_number', 'phone_number'],
				[$providerId, ProviderService::SETTING_MAPPING_GENDER, 'gender', 'gender'],
				[$providerId, ProviderService::SETTING_RESOLVE_NESTED_AND_FALLBACK_CLAIMS_MAPPING, '0', '0'],
				[$providerId, ProviderService::SETTING_MAPPING_PRONOUNS, 'pronouns', 'pronouns'],
				[$providerId, ProviderService::SETTING_MAPPING_BIRTHDATE, 'birthdate', 'birthdate'],
			]);

		$this->userMapper
			->method('getOrCreate')
			->willReturn($backendUser);

		$this->userManager
			->method('get')
			->willReturn($user);

		$backendUser->expects(self::once())
			->method('setDisplayName')
			->with($name);
		$user->expects(self::once())
			->method('setSystemEMailAddress')
			->with($email);
		$user->expects(self::once())
			->method('setQuota')
			->with($quota);

		$this->provisioningService->provisionUser(
			$userId,
			$providerId,
			(object)[
				'email' => $email,
				'name' => $name,
				'quota' => $quota
			]
		);
	}

	public function testProvisionUserInvalidProperties(): void {
		$user = $this->createMock(IUser::class);
		$email = 'userEmail@email.com';
		$name = 'userName';
		$quota = '1234';
		$userId = 'userId123';
		$providerId = 312;

		$backendUser = $this->getMockBuilder(TestProvisioningBackendUser::class)
			->onlyMethods(['getUserId', 'setUserId', 'getDisplayName', 'setDisplayName'])
			->getMock();
		$backendUser->method('getUserId')
			->willReturn($userId);

		$this->providerService
			->method('getSetting')
			->willReturnMap([
				[$providerId, ProviderService::SETTING_MAPPING_EMAIL, 'email', 'email'],
				[$providerId, ProviderService::SETTING_MAPPING_DISPLAYNAME, 'name', 'name'],
				[$providerId, ProviderService::SETTING_MAPPING_QUOTA, 'quota', 'quota'],
				[$providerId, ProviderService::SETTING_GROUP_PROVISIONING, '0', '0'],
				[$providerId, ProviderService::SETTING_MAPPING_LANGUAGE, 'language', 'language'],
				[$providerId, ProviderService::SETTING_MAPPING_LOCALE, 'locale', 'locale'],
				[$providerId, ProviderService::SETTING_MAPPING_ADDRESS, 'address', 'address'],
				[$providerId, ProviderService::SETTING_MAPPING_STREETADDRESS, 'street_address', 'street_address'],
				[$providerId, ProviderService::SETTING_MAPPING_POSTALCODE, 'postal_code', 'postal_code'],
				[$providerId, ProviderService::SETTING_MAPPING_LOCALITY, 'locality', 'locality'],
				[$providerId, ProviderService::SETTING_MAPPING_REGION, 'region', 'region'],
				[$providerId, ProviderService::SETTING_MAPPING_COUNTRY, 'country', 'country'],
				[$providerId, ProviderService::SETTING_MAPPING_WEBSITE, 'website', 'website'],
				[$providerId, ProviderService::SETTING_MAPPING_AVATAR, 'avatar', 'avatar'],
				[$providerId, ProviderService::SETTING_MAPPING_TWITTER, 'twitter', 'twitter'],
				[$providerId, ProviderService::SETTING_MAPPING_FEDIVERSE, 'fediverse', 'fediverse'],
				[$providerId, ProviderService::SETTING_MAPPING_ORGANISATION, 'organisation', 'organisation'],
				[$providerId, ProviderService::SETTING_MAPPING_ROLE, 'role', 'role'],
				[$providerId, ProviderService::SETTING_MAPPING_HEADLINE, 'headline', 'headline'],
				[$providerId, ProviderService::SETTING_MAPPING_BIOGRAPHY, 'biography', 'biography'],
				[$providerId, ProviderService::SETTING_MAPPING_PHONE, 'phone_number', 'phone_number'],
				[$providerId, ProviderService::SETTING_MAPPING_GENDER, 'gender', 'gender'],
				[$providerId, ProviderService::SETTING_RESOLVE_NESTED_AND_FALLBACK_CLAIMS_MAPPING, '0', '0'],
				[$providerId, ProviderService::SETTING_MAPPING_PRONOUNS, 'pronouns', 'pronouns'],
				[$providerId, ProviderService::SETTING_MAPPING_BIRTHDATE, 'birthdate', 'birthdate'],
			]);

		$this->userMapper
			->method('getOrCreate')
			->willReturn($backendUser);

		$this->userManager
			->method('get')
			->willReturn($user);

		$backendUser->expects(self::once())
			->method('setDisplayName')
			->with($name);
		$user->expects(self::once())
			->method('setSystemEMailAddress')
			->with($email);
		$user->expects(self::once())
			->method('setQuota')
			->with($quota);

		$twitterProperty = 'undefined';
		$property = $this->createMock(IAccountProperty::class);
		$property->method('getName')->willReturn('twitter');
		$property->method('getScope')->willReturn(IAccountManager::SCOPE_LOCAL);
		$property->method('getValue')->willReturnCallback(function () use (&$twitterProperty) {
			return $twitterProperty;
		});

		/** @var IAccount|MockObject */
		$account = $this->createMock(IAccount::class);
		$account->expects(self::exactly(2))
			->method('setProperty')
			->with('twitter', self::anything())
			->willReturnCallback(function ($_, string $prop) use (&$twitterProperty, $account) {
				$twitterProperty = $prop;
				return $account;
			});
		$account->expects(self::atLeastOnce())
			->method('getProperty')
			->with('twitter')
			->willReturn($property);

		$this->accountManager->expects(self::once())
			->method('getAccount')
			->with($user)
			->willReturn($account);

		$this->accountManager->expects(self::exactly(2))
			->method('updateAccount')
			->with($account)
			->willReturnCallback(fn ($account) => match($account->getProperty('twitter')->getValue()) {
				'' => null,
				'invalid@twitter' => throw new InvalidArgumentException(IAccountManager::PROPERTY_TWITTER),
				default => self::fail('Unexpected update account call'),
			});

		$this->provisioningService->provisionUser(
			$userId,
			$providerId,
			(object)[
				'email' => $email,
				'name' => $name,
				'quota' => $quota,
				'twitter' => 'invalid@twitter'
			]
		);
	}

	public static function dataGetClaimValues(): array {
		return [
			'flat simple key' => [
				'email',
				(object)['email' => 'alice@example.com'],
				'alice@example.com',
			],
			'nested via dot' => [
				'custom.nickname',
				(object)['custom' => (object)['nickname' => 'alice']],
				'alice',
			],
			'URL-based flat key' => [
				'https://idp.example.com/claims/groups',
				(object)['https://idp.example.com/claims/groups' => ['admin', 'users']],
				['admin', 'users'],
			],
			'URL key with nested navigation' => [
				'https://idp.example.com/attrs.role',
				(object)['https://idp.example.com/attrs' => (object)['role' => 'admin']],
				'admin',
			],
			'URL key with dotted sub-key' => [
				'https://idp.example.com/attrs.user.role',
				(object)['https://idp.example.com/attrs' => (object)['user.role' => 'admin']],
				'admin',
			],
			'deep nesting three levels' => [
				'a.b.c',
				(object)['a' => (object)['b' => (object)['c' => 'deep']]],
				'deep',
			],
			'pipe fallback first match' => [
				'missing | email',
				(object)['email' => 'bob@example.com'],
				'bob@example.com',
			],
			'pipe fallback second match' => [
				'primary_email | email',
				(object)['primary_email' => 'first@example.com', 'email' => 'second@example.com'],
				'first@example.com',
			],
			'non-existent path returns null' => [
				'does.not.exist',
				(object)['other' => 'value'],
				null,
			],
			'empty path returns null' => [
				'',
				(object)['key' => 'value'],
				null,
			],
			'literal dot key takes precedence over nested' => [
				'a.b',
				(object)['a.b' => 'flat', 'a' => (object)['b' => 'nested']],
				'flat',
			],
			'array payload' => [
				'user.name',
				['user' => ['name' => 'alice']],
				'alice',
			],
			'URL key as array payload' => [
				'https://idp.example.com/claims/roles',
				['https://idp.example.com/claims/roles' => ['editor']],
				['editor'],
			],
		];
	}

	#[DataProvider('dataGetClaimValues')]
	public function testGetClaimValues(string $claimPath, object|array $tokenPayload, mixed $expected): void {
		$providerId = 1;

		$this->providerService
			->method('getSetting')
			->willReturnMap([
				[$providerId, ProviderService::SETTING_RESOLVE_NESTED_AND_FALLBACK_CLAIMS_MAPPING, '0', '1'],
			]);

		$result = $this->provisioningService->getClaimValues($tokenPayload, $claimPath, $providerId);
		$this->assertEquals($expected, $result);
	}

	public static function dataResolveLanguage(): array {
		return [
			'Nextcloud language code' => ['de', 'de'],
			'Nextcloud language code with region' => ['de_DE', 'de_DE'],
			'BCP47 tag' => ['de-DE', 'de_DE'],
			'BCP47 tag with different case' => ['DE-de', 'de_DE'],
			'BCP47 tag falls back to primary language' => ['fr-FR', 'fr'],
			'English is always available' => ['en', 'en'],
			'English BCP47 tag falls back to English' => ['en-US', 'en'],
			'Unknown language' => ['xx', null],
			'Unknown BCP47 tag' => ['xx-XX', null],
			'Empty string' => ['', null],
		];
	}

	#[DataProvider('dataResolveLanguage')]
	public function testResolveLanguage(string $language, ?string $expected): void {
		$this->l10nFactory
			->method('findAvailableLanguages')
			->willReturn(['de', 'de_DE', 'fr', 'pt_BR']);

		$this->assertSame($expected, $this->provisioningService->resolveLanguage($language));
	}

	public function testGetClaimValuesWithoutNestedResolution(): void {
		$providerId = 1;

		$this->providerService
			->method('getSetting')
			->willReturnMap([
				[$providerId, ProviderService::SETTING_RESOLVE_NESTED_AND_FALLBACK_CLAIMS_MAPPING, '0', '0'],
			]);

		// With nested resolution disabled, dot-containing keys should still work as literal keys
		$payload = (object)['https://idp.example.com/claims/groups' => ['admin']];
		$result = $this->provisioningService->getClaimValues($payload, 'https://idp.example.com/claims/groups', $providerId);
		$this->assertEquals(['admin'], $result);

		// But nested navigation should NOT work
		$payload = (object)['custom' => (object)['nickname' => 'alice']];
		$result = $this->provisioningService->getClaimValues($payload, 'custom.nickname', $providerId);
		$this->assertNull($result);
	}

	public static function dataProvisionUserGroups() {
		return [
			[
				'1',
				'groupName1',
				(object)[
					'groups' => [
						(object)[
							'gid' => '1',
							'displayName' => 'groupName1'
						]
					],
				],
				'',
				true,
			],
			// a single group without an enclosing array
			[
				'1',
				'groupName1',
				(object)[
					'groups' => (object)[
						'gid' => '1',
						'displayName' => 'groupName1',
					],
				],
				'',
				true,
			],
			[
				'1',
				'groupName1',
				(object)[
					'groups' => '{"gid":"1","displayName":"groupName1"}',
				],
				'',
				true,
			],
			[
				'1',
				'group2',
				(object)[
					'groups' => [
						'group2'
					],
				],
				'',
				true,
			],
			[
				'1_Group_Import',
				'Imported from OIDC',
				(object)[
					'groups' => [
						(object)[
							'gid' => '1_Group_Import',
							'displayName' => 'Imported from OIDC',
						],
						(object)[
							'gid' => '10_Group_NoImport',
							'displayName' => 'Not Imported',
						]
					],
				],
				'/^1_/',
				false
			],
			[
				'1',
				'users_nextcloud',
				(object)[
					'groups' => [
						'users_nextcloud',
						'users',
					],
				],
				'nextcloud',
				false,
			],
		];
	}

	#[DataProvider('dataProvisionUserGroups')]
	public function testProvisionUserGroups(string $gid, string $displayName, object $payload, string $group_whitelist, bool $expect_delete_local_group): void {
		$user = $this->createMock(IUser::class);
		$group = $this->createMock(IGroup::class);
		$local_group = $this->createMock(IGroup::class);
		$providerId = 421;

		$this->providerService
			->method('getSetting')
			->willReturnMap([
				[$providerId, ProviderService::SETTING_GROUP_WHITELIST_REGEX, '', $group_whitelist],
				[$providerId, ProviderService::SETTING_MAPPING_GROUPS, 'groups', 'groups'],
				[$providerId, ProviderService::SETTING_AZURE_GROUP_NAMES, '0', '0'],
				[$providerId, ProviderService::SETTING_RESOLVE_NESTED_AND_FALLBACK_CLAIMS_MAPPING, '0', '0'],
			]);

		$this->groupManager
			->method('getUserGroupIds')
			->with($user)
			->willReturn(['local_group']);

		$this->groupManager
			->method('get')
			->with('local_group')
			->willReturn($local_group);

		$local_group
			->method('getGID')
			->willReturn('local_group');

		$local_group->expects($expect_delete_local_group ? self::once() : self::never())
			->method('removeUser')
			->with($user);

		$this->idService->method('getId')
			->willReturn($gid);

		$this->groupManager->expects(self::once())
			->method('createGroup')
			->with($gid)
			->willReturn($group);

		$group->expects(self::once())
			->method('addUser')
			->with($user);
		$group->expects(empty($displayName) ? self::never() : self::once())
			->method('setDisplayName')
			->with($displayName);

		$this->provisioningService->provisionUserGroups(
			$user,
			$providerId,
			$payload
		);
	}

	public static function dataGetSyncGroupsOfToken(): array {
		return [
			'a single group name' => ['group1', ['group1'], ['group1']],
			'comma separated group names' => ['group1, group2 ,group3', ['group1', 'group2', 'group3'], ['group1', 'group2', 'group3']],
			'an array of group names' => [['group1', 'group2'], ['group1', 'group2'], ['group1', 'group2']],
			'an array of group objects' => [
				[(object)['gid' => 'id1', 'displayName' => 'group1'], (object)['gid' => 'id2', 'displayName' => 'group2']],
				['id1', 'id2'],
				['group1', 'group2'],
			],
			'an array of JSON-encoded group objects' => [['{"gid":"id1","displayName":"group1"}'], ['id1'], ['group1']],
			'a single group object' => [(object)['gid' => 'id1', 'displayName' => 'group1'], ['id1'], ['group1']],
			'a single JSON-encoded group object' => ['{"gid":"id1","displayName":"group1"}', ['id1'], ['group1']],
			'a single group object without display name' => [(object)['gid' => 'id1'], ['id1'], [null]],
			'a JSON-encoded list of group names' => ['["group1","group2"]', ['group1', 'group2'], ['group1', 'group2']],
			'a JSON-encoded list of group objects' => [
				'[{"gid":"id1","displayName":"group1"},{"gid":"id2","displayName":"group2"}]',
				['id1', 'id2'],
				['group1', 'group2'],
			],
			'an object keyed by group name' => [
				(object)['group1' => (object)['gid' => 'id1', 'displayName' => 'group1']],
				['id1'],
				['group1'],
			],
			'an empty claim' => ['', [], []],
			'an empty array' => [[], [], []],
		];
	}

	#[DataProvider('dataGetSyncGroupsOfToken')]
	public function testGetSyncGroupsOfToken(mixed $claimValue, array $expectedGids, array $expectedDisplayNames): void {
		$providerId = 421;

		$this->providerService
			->method('getSetting')
			->willReturnMap([
				[$providerId, ProviderService::SETTING_GROUP_WHITELIST_REGEX, '', ''],
				[$providerId, ProviderService::SETTING_MAPPING_GROUPS, 'groups', 'groups'],
				[$providerId, ProviderService::SETTING_AZURE_GROUP_NAMES, '0', '0'],
				[$providerId, ProviderService::SETTING_RESOLVE_NESTED_AND_FALLBACK_CLAIMS_MAPPING, '0', '0'],
			]);

		$this->idService->method('getId')->willReturnArgument(1);

		$syncGroups = $this->provisioningService->getSyncGroupsOfToken($providerId, (object)['groups' => $claimValue]);

		$this->assertNotNull($syncGroups);
		$this->assertSame($expectedGids, array_column($syncGroups, 'gid'));
		$this->assertSame($expectedDisplayNames, array_map(
			static fn (object $group): ?string => $group->displayName ?? null,
			$syncGroups
		));
	}

	public static function dataHasGroups(): array {
		return [
			'a single group name' => ['group1', true],
			'comma separated group names' => ['group1,group2', true],
			'an array of group names' => [['group1'], true],
			'an array of group objects' => [[(object)['gid' => 'id1', 'displayName' => 'group1']], true],
			'a single group object' => [(object)['gid' => 'id1', 'displayName' => 'group1'], true],
			'a single JSON-encoded group object' => ['{"gid":"id1","displayName":"group1"}', true],
			'a JSON-encoded list of group names' => ['["group1","group2"]', true],
			'zero as group name' => ['0', true],
			'an empty claim' => ['', false],
			'an empty array' => [[], false],
			'a null claim' => [null, false],
			'a claim without group names' => [',  ,', false],
		];
	}

	#[DataProvider('dataHasGroups')]
	public function testHasGroups(mixed $claimValue, bool $expected): void {
		$providerId = 421;

		$this->providerService
			->method('getSetting')
			->willReturnMap([
				[$providerId, ProviderService::SETTING_MAPPING_GROUPS, 'groups', 'groups'],
				[$providerId, ProviderService::SETTING_RESOLVE_NESTED_AND_FALLBACK_CLAIMS_MAPPING, '0', '0'],
			]);

		$this->assertSame(
			$expected,
			$this->provisioningService->hasGroups($providerId, (object)['groups' => $claimValue])
		);
	}

	public static function dataGroupIdsOfNestedAndScalarClaims(): array {
		return [
			'a numeric gid' => [(object)['gid' => 12345, 'displayName' => 'numeric'], ['12345']],
			'zero as a numeric gid' => [(object)['gid' => 0, 'displayName' => 'zero'], ['0']],
			'a boolean gid' => [(object)['gid' => true, 'displayName' => 'boolean'], ['1']],
			'an array as gid' => [(object)['gid' => ['id1'], 'displayName' => 'array'], []],
			'an object as gid' => [(object)['gid' => (object)['id' => 'id1'], 'displayName' => 'object'], []],
			'a numeric gid as a JSON-encoded string' => ['{"gid":12345,"displayName":"numeric"}', ['12345']],
		];
	}

	#[DataProvider('dataGroupIdsOfNestedAndScalarClaims')]
	public function testGroupIdsAreReadAsStrings(mixed $groupEntry, array $expectedGroupIds): void {
		$providerId = 421;

		$this->providerService
			->method('getSetting')
			->willReturnMap([
				[$providerId, ProviderService::SETTING_GROUP_WHITELIST_REGEX, '', ''],
				[$providerId, ProviderService::SETTING_MAPPING_GROUPS, 'groups', 'groups'],
				[$providerId, ProviderService::SETTING_AZURE_GROUP_NAMES, '0', '0'],
				[$providerId, ProviderService::SETTING_RESOLVE_NESTED_AND_FALLBACK_CLAIMS_MAPPING, '0', '0'],
			]);

		$this->idService->method('getId')->willReturnArgument(1);

		// Group ids are strings, but a claim may carry any JSON value in the gid: scalars are
		// stringified, and a nested array or object cannot identify a group and is skipped.
		$syncGroups = $this->provisioningService->getSyncGroupsOfToken(
			$providerId,
			(object)['groups' => [$groupEntry]]
		);

		$this->assertNotNull($syncGroups);
		$this->assertSame($expectedGroupIds, array_column($syncGroups, 'gid'));
	}

	public function testGroupsWithoutGidAreSkipped(): void {
		$providerId = 421;

		$this->providerService
			->method('getSetting')
			->willReturnMap([
				[$providerId, ProviderService::SETTING_GROUP_WHITELIST_REGEX, '', ''],
				[$providerId, ProviderService::SETTING_MAPPING_GROUPS, 'groups', 'groups'],
				[$providerId, ProviderService::SETTING_AZURE_GROUP_NAMES, '0', '0'],
				[$providerId, ProviderService::SETTING_RESOLVE_NESTED_AND_FALLBACK_CLAIMS_MAPPING, '0', '0'],
			]);

		$this->idService->method('getId')->willReturnArgument(1);

		// A group without a gid cannot be provisioned, no matter whether it was received as an
		// object or as a JSON-encoded string. "0" is a valid gid and has to be kept.
		$idTokenPayload = (object)[
			'groups' => [
				(object)['gid' => '', 'displayName' => 'emptyGid'],
				(object)['displayName' => 'noGid'],
				'{"gid":"","displayName":"emptyGidAsJsonString"}',
				'{"displayName":"noGidAsJsonString"}',
				'{"gid":null,"displayName":"nullGidAsJsonString"}',
				'{"gid":"0","displayName":"zero"}',
				'plainGroup',
			],
		];

		$syncGroups = $this->provisioningService->getSyncGroupsOfToken($providerId, $idTokenPayload);

		$this->assertNotNull($syncGroups);
		$this->assertSame(['0', 'plainGroup'], array_column($syncGroups, 'gid'));
		$this->assertSame(['zero', 'plainGroup'], array_column($syncGroups, 'displayName'));
	}

}
