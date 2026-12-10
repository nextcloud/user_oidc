<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use NCU\User\Directory\AlreadyAssignedException;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use OCA\UserOIDC\Db\UserMapper;
use OCA\UserOIDC\Service\LocalIdService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class UserMapperTest extends TestCase {
	private LocalIdService&MockObject $idService;
	private IUserDirectory&MockObject $directory;
	private IConfig&MockObject $config;
	private UserMapper $userMapper;

	public function setUp(): void {
		parent::setUp();

		$this->idService = $this->createMock(LocalIdService::class);
		$this->directory = $this->createMock(IUserDirectory::class);
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getSystemValue')->with('user_oidc', [])->willReturn([]);
		$this->userMapper = new UserMapper($this->directory, $this->idService, $this->config);
	}

	private function entry(string $uid, string $externalId, string $backendId = UserMapper::BACKEND_ID): IDirectoryEntry&MockObject {
		$entry = $this->createMock(IDirectoryEntry::class);
		$entry->method('getLegacyUid')->willReturn($uid);
		$entry->method('getIdentifier')->willReturn($uid);
		$entry->method('getExternalId')->willReturn($externalId);
		$entry->method('getBackendId')->willReturn($backendId);
		return $entry;
	}

	public static function dataCreate(): array {
		return [
			// unique uid
			[1, 'user@example.com', '2f891889123bd20b298fced19fc270faf0013523c5949ac629fbb8a0ac7d5d29', false, '2f891889123bd20b298fced19fc270faf0013523c5949ac629fbb8a0ac7d5d29'],
			[2, 'user@example.com', '4486f1cf00ba2d6d6c7c668a31b238c2b140d469f3bd86cc1a671e8136bac2c0', false, '4486f1cf00ba2d6d6c7c668a31b238c2b140d469f3bd86cc1a671e8136bac2c0'],
			[1, 'user1@example.com', 'f322b84fc7b972957d0f3cadb70d5528a77fc2b076ab4d7de4e5a41c44f729b9', false, 'f322b84fc7b972957d0f3cadb70d5528a77fc2b076ab4d7de4e5a41c44f729b9'],

			// no unique uid
			[1, 'user1@example.com', 'user1@example.com', false, 'user1@example.com'],
			[2, 'user1@example.com', 'user1@example.com', false, 'user1@example.com'],
			[2, 'very-long-user-email-adress-with-over-64-characters!!@example.com', 'very-long-user-email-adress-with-over-64-characters!!@example.com', false, 'd58d7aafa7642529dfa27dcf89f8d70dfdce97fbc8bcd80ef75f0bdb1b8fd527'],

			// id4me always uses unique uid
			[1, 'user1@example.com', '29d8436003cedbf722538e94a9f72e7412471403bbbc1799029424661317a571', true, '29d8436003cedbf722538e94a9f72e7412471403bbbc1799029424661317a571'],
			[1, 'user1@example.com', '29d8436003cedbf722538e94a9f72e7412471403bbbc1799029424661317a571', true, '29d8436003cedbf722538e94a9f72e7412471403bbbc1799029424661317a571'],

			// unique uid with provider prefix
			[1, 'user1@example.com', 'provider-user1@example.com', false, 'provider-user1@example.com'],
			[2, 'user1@example.com', 'provider-user1@example.com', false, 'provider-user1@example.com'],
		];
	}

	#[DataProvider('dataCreate')]
	public function testCreate(int $providerId, string $sub, string $generatedId, bool $id4me, string $expected): void {
		$this->directory->expects($id4me ? self::never() : self::once())
			->method('getByExternalId')
			->with(UserMapper::BACKEND_ID, $providerId . ':' . $sub)
			->willReturn(null);
		$this->idService->expects(self::once())->method('getId')->with($providerId, $sub, $id4me)->willReturn($generatedId);
		$this->directory->method('getByLegacyUid')->with($expected)->willReturn(null);

		$externalId = $id4me ? 'uid:' . $expected : $providerId . ':' . $sub;
		$this->directory->expects(self::once())
			->method('assign')
			->with(UserMapper::BACKEND_ID, $externalId, $expected)
			->willReturn($this->entry($expected, $externalId));

		$user = $this->userMapper->getOrCreate($providerId, $sub, $id4me, $created);
		Assert::assertSame($expected, $user->getUserId());
		Assert::assertTrue($created);
	}

	public function testCreateHashesOverlongSub(): void {
		$externalId = '1:' . hash('sha256', str_repeat('a', 300));
		$this->directory->expects(self::once())->method('getByExternalId')->with(UserMapper::BACKEND_ID, $externalId)->willReturn(null);
		$this->idService->expects(self::once())->method('getId')->willReturn('short-user-id');
		$this->directory->expects(self::once())
			->method('assign')
			->with(UserMapper::BACKEND_ID, $externalId, 'short-user-id')
			->willReturn($this->entry('short-user-id', $externalId));

		$this->userMapper->getOrCreate(1, str_repeat('a', 300));
	}

	public function testGetOrCreateBackfillsExistingUserWithoutStableIdentifier(): void {
		// simulates an account provisioned before provider_id/sub existed:
		// not found by that pair yet, but its computed uid already exists
		$existing = $this->entry('existing-user', 'uid:existing-user');
		$existing->method('getDisplayName')->willReturn('Existing User');

		$this->directory->expects(self::once())->method('getByExternalId')->with(UserMapper::BACKEND_ID, '5:the-sub')->willReturn(null);
		$this->idService->expects(self::once())->method('getId')->willReturn('existing-user');
		$this->directory->method('getByLegacyUid')->with('existing-user')->willReturn($existing);
		$this->directory->expects(self::once())
			->method('setExternalId')
			->with($existing, '5:the-sub')
			->willReturn($this->entry('existing-user', '5:the-sub'));
		$this->directory->expects(self::never())->method('assign');

		$user = $this->userMapper->getOrCreate(5, 'the-sub', created: $created);
		Assert::assertSame('5:the-sub', $user->getEntry()?->getExternalId());
		Assert::assertFalse($created);
	}

	public function testGetOrCreateReturnsExistingUserByProviderAndSubWithoutComputingAUid(): void {
		$existing = $this->entry('existing-user', '5:the-sub');
		$this->directory->expects(self::once())->method('getByExternalId')->with(UserMapper::BACKEND_ID, '5:the-sub')->willReturn($existing);
		$this->idService->expects(self::never())->method('getId');
		$this->directory->expects(self::never())->method('assign');

		$user = $this->userMapper->getOrCreate(5, 'the-sub');
		Assert::assertSame($existing, $user->getEntry());
	}

	public function testGetOrCreateDoesNotResolveId4meThroughProviderAndSub(): void {
		$existing = $this->entry('id4me-user', 'uid:id4me-user');
		$this->directory->expects(self::never())->method('getByExternalId');
		$this->idService->expects(self::once())->method('getId')->with(1, 'alice', true)->willReturn('id4me-user');
		$this->directory->method('getByLegacyUid')->with('id4me-user')->willReturn($existing);
		$this->directory->expects(self::never())->method('setExternalId');
		$this->directory->expects(self::never())->method('assign');

		$user = $this->userMapper->getOrCreate(1, 'alice', true);
		Assert::assertSame($existing, $user->getEntry());
	}

	public static function dataNotOwnUser(): array {
		return [
			'user of another backend' => ['alice', 'alice', 'database'],
			'uid only matching case-insensitively' => ['Alice', 'alice', UserMapper::BACKEND_ID],
		];
	}

	#[DataProvider('dataNotOwnUser')]
	public function testGetUserIgnoresOtherUsers(string $requested, string $stored, string $backendId): void {
		$this->directory->method('getByLegacyUid')->with($requested)->willReturn($this->entry($stored, 'uid:' . $stored, $backendId));

		$this->expectException(DoesNotExistException::class);
		$this->userMapper->getUser($requested);
	}

	public function testGetOrCreateUsesAccountOfAnotherBackend(): void {
		$this->directory->method('getByExternalId')->willReturn(null);
		$this->idService->method('getId')->willReturn('Alice');
		$this->directory->method('getByLegacyUid')->with('Alice')->willReturn($this->entry('alice', 'alice', 'database'));
		$this->directory->expects(self::never())->method('assign');
		$this->directory->expects(self::never())->method('setExternalId');
		$this->directory->expects(self::never())->method('setDisplayName');

		$user = $this->userMapper->getOrCreate(5, 'the-sub', created: $created);
		Assert::assertSame('alice', $user->getUserId());
		Assert::assertNull($user->getEntry());
		Assert::assertFalse($created);

		$user->setDisplayName('Not stored');
		Assert::assertSame($user, $this->userMapper->update($user));
	}

	public function testGetOrCreateRefusesUidOfOwnUserDifferingByCase(): void {
		$this->directory->method('getByExternalId')->willReturn(null);
		$this->idService->method('getId')->willReturn('Alice');
		$this->directory->method('getByLegacyUid')->with('Alice')->willReturn($this->entry('alice', '5:other-sub'));
		$this->directory->expects(self::once())
			->method('assign')
			->with(UserMapper::BACKEND_ID, '5:the-sub', 'Alice')
			->willThrowException(new AlreadyAssignedException('Alice is already assigned to another user'));

		$this->expectException(AlreadyAssignedException::class);
		$this->userMapper->getOrCreate(5, 'the-sub');
	}

	public static function dataMatchEmail(): array {
		return [
			'default' => [[], true],
			'enabled' => [['user_search_match_emails' => true], true],
			'disabled' => [['user_search_match_emails' => false], false],
		];
	}

	#[DataProvider('dataMatchEmail')]
	public function testSearchHonorsMatchEmailSetting(array $systemConfig, bool $matchEmail): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->with('user_oidc', [])->willReturn($systemConfig);
		$this->directory->expects(self::once())
			->method('search')
			->with(UserMapper::BACKEND_ID, 'ali', 10, 5, $matchEmail)
			->willReturn([$this->entry('alice', '5:the-sub')]);

		$mapper = new UserMapper($this->directory, $this->idService, $config);
		Assert::assertSame(['alice' => ''], $mapper->findDisplayNames('ali', 10, 5));
	}
}
