<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use OCA\UserOIDC\Db\User;
use OCA\UserOIDC\Db\UserMapper;
use OCA\UserOIDC\Service\LocalIdService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class UserMapperTest extends TestCase {

	/** @var LocalIdService|MockObject */
	private $idService;

	/** @var IDBConnection|MockObject */
	private $db;

	/** @var UserMapper|MockObject */
	private $userMapper;

	/** @var Iconfig|MockObject */
	private $config;

	public function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->idService = $this->createMock(LocalIdService::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->userMapper = $this->getMockBuilder(UserMapper::class)
			->setConstructorArgs([$this->db, $this->idService, $this->config])
			->onlyMethods(['getUser', 'getByProviderAndSub', 'insert', 'update'])
			->getMock();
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
		$this->userMapper->expects($id4me ? self::never() : self::once())
			->method('getByProviderAndSub')
			->willThrowException(new DoesNotExistException('No user'));

		$this->idService->expects(self::once())->method('getId')->with($providerId, $sub, $id4me)->willReturn($generatedId);

		$this->userMapper->expects(self::once())
			->method('getUser')
			->willThrowException(new DoesNotExistException('No user'));

		$this->userMapper->expects(self::once())
			->method('insert')
			->willReturnCallback(function ($arg) {
				return $arg;
			});
		$this->userMapper->expects(self::never())->method('update');

		$user = $this->userMapper->getOrCreate($providerId, $sub, $id4me);
		Assert::assertEquals($expected, $user->getUserId());
		Assert::assertSame($id4me ? null : $providerId, $user->getProviderId());
		Assert::assertSame($id4me ? null : $sub, $user->getSub());
	}

	public function testCreateHashesOverlongSub(): void {
		$longSub = str_repeat('a', 300);

		$this->userMapper->expects(self::once())
			->method('getByProviderAndSub')
			->willThrowException(new DoesNotExistException('No user'));

		$this->idService->expects(self::once())->method('getId')->willReturn('short-user-id');

		$this->userMapper->expects(self::once())
			->method('getUser')
			->willThrowException(new DoesNotExistException('No user'));

		$this->userMapper->expects(self::once())
			->method('insert')
			->willReturnCallback(function ($arg) {
				return $arg;
			});

		$user = $this->userMapper->getOrCreate(1, $longSub);
		Assert::assertSame(hash('sha256', $longSub), $user->getSub());
	}

	public function testGetOrCreateBackfillsExistingUserWithoutStableIdentifier(): void {
		// simulates an account provisioned before provider_id/sub existed:
		// not found by that pair yet, but its computed uid already exists
		$existing = new User();
		$existing->setUserId('existing-user');
		$existing->setDisplayName('Existing User');

		$this->userMapper->expects(self::once())
			->method('getByProviderAndSub')
			->willThrowException(new DoesNotExistException('No user'));

		$this->idService->expects(self::once())->method('getId')->willReturn('existing-user');

		$this->userMapper->expects(self::once())
			->method('getUser')
			->willReturn($existing);

		$this->userMapper->expects(self::once())
			->method('update')
			->willReturnCallback(function ($arg) {
				return $arg;
			});
		$this->userMapper->expects(self::never())->method('insert');

		$user = $this->userMapper->getOrCreate(5, 'the-sub');
		Assert::assertSame(5, $user->getProviderId());
		Assert::assertSame('the-sub', $user->getSub());
	}

	public function testGetOrCreateReturnsExistingUserByProviderAndSubWithoutComputingAUid(): void {
		$existing = new User();
		$existing->setUserId('existing-user');
		$existing->setDisplayName('Existing User');
		$existing->setProviderId(5);
		$existing->setSub('the-sub');

		$this->userMapper->expects(self::once())
			->method('getByProviderAndSub')
			->with(5, 'the-sub')
			->willReturn($existing);

		$this->idService->expects(self::never())->method('getId');
		$this->userMapper->expects(self::never())->method('getUser');
		$this->userMapper->expects(self::never())->method('update');
		$this->userMapper->expects(self::never())->method('insert');

		$user = $this->userMapper->getOrCreate(5, 'the-sub');
		Assert::assertSame($existing, $user);
	}

	public function testGetOrCreateDoesNotResolveId4meThroughProviderAndSub(): void {
		$existing = new User();
		$existing->setUserId('id4me-user');
		$existing->setDisplayName('ID4me User');

		$this->userMapper->expects(self::never())->method('getByProviderAndSub');
		$this->idService->expects(self::once())->method('getId')->with(1, 'alice', true)->willReturn('id4me-user');
		$this->userMapper->expects(self::once())
			->method('getUser')
			->with('id4me-user')
			->willReturn($existing);
		$this->userMapper->expects(self::never())->method('update');
		$this->userMapper->expects(self::never())->method('insert');

		$user = $this->userMapper->getOrCreate(1, 'alice', true);
		Assert::assertSame($existing, $user);
	}

	public function testGetOrCreateReturnsRowInsertedByParallelRequest(): void {
		$winner = new User();
		$winner->setUserId('raced-user');
		$winner->setDisplayName('Raced User');
		$winner->setProviderId(5);
		$winner->setSub('the-sub');

		$lookupCalls = 0;
		$this->userMapper->expects(self::exactly(2))
			->method('getByProviderAndSub')
			->willReturnCallback(function () use (&$lookupCalls, $winner) {
				$lookupCalls++;
				if ($lookupCalls === 1) {
					throw new DoesNotExistException('No user');
				}
				return $winner;
			});

		$this->idService->expects(self::once())->method('getId')->willReturn('raced-user');

		$this->userMapper->expects(self::once())
			->method('getUser')
			->willThrowException(new DoesNotExistException('No user'));

		$uniqueViolation = $this->createMock(Exception::class);
		$uniqueViolation->method('getReason')->willReturn(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$this->userMapper->expects(self::once())
			->method('insert')
			->willThrowException($uniqueViolation);

		$created = null;
		$user = $this->userMapper->getOrCreate(5, 'the-sub', created: $created);
		Assert::assertSame($winner, $user);
		Assert::assertFalse($created);
	}

	public function testGetOrCreateRaceFallsBackToUserIdLookup(): void {
		// the conflict may be on the user_id unique index only, e.g. a row
		// provisioned before provider_id/sub existed or a cross-provider uid
		// collision: the (provider, sub) lookup misses, the uid one wins
		$winner = new User();
		$winner->setUserId('raced-user');
		$winner->setDisplayName('Raced User');

		$this->userMapper->expects(self::exactly(2))
			->method('getByProviderAndSub')
			->willThrowException(new DoesNotExistException('No user'));

		$this->idService->expects(self::once())->method('getId')->willReturn('raced-user');

		$getUserCalls = 0;
		$this->userMapper->expects(self::exactly(2))
			->method('getUser')
			->with('raced-user')
			->willReturnCallback(function () use (&$getUserCalls, $winner) {
				$getUserCalls++;
				if ($getUserCalls === 1) {
					throw new DoesNotExistException('No user');
				}
				return $winner;
			});

		$uniqueViolation = $this->createMock(Exception::class);
		$uniqueViolation->method('getReason')->willReturn(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$this->userMapper->expects(self::once())
			->method('insert')
			->willThrowException($uniqueViolation);

		$user = $this->userMapper->getOrCreate(5, 'the-sub');
		Assert::assertSame($winner, $user);
	}

	public function testGetOrCreateRaceResolvesForId4meByUserId(): void {
		$winner = new User();
		$winner->setUserId('id4me-user');

		$this->userMapper->expects(self::never())->method('getByProviderAndSub');
		$this->idService->expects(self::once())->method('getId')->with(1, 'alice', true)->willReturn('id4me-user');

		$getUserCalls = 0;
		$this->userMapper->expects(self::exactly(2))
			->method('getUser')
			->with('id4me-user')
			->willReturnCallback(function () use (&$getUserCalls, $winner) {
				$getUserCalls++;
				if ($getUserCalls === 1) {
					throw new DoesNotExistException('No user');
				}
				return $winner;
			});

		$uniqueViolation = $this->createMock(Exception::class);
		$uniqueViolation->method('getReason')->willReturn(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION);
		$this->userMapper->expects(self::once())
			->method('insert')
			->willThrowException($uniqueViolation);

		$user = $this->userMapper->getOrCreate(1, 'alice', true);
		Assert::assertSame($winner, $user);
	}

	public function testGetOrCreateRethrowsOtherDatabaseErrors(): void {
		$this->userMapper->expects(self::once())
			->method('getByProviderAndSub')
			->willThrowException(new DoesNotExistException('No user'));

		$this->idService->expects(self::once())->method('getId')->willReturn('raced-user');

		$this->userMapper->expects(self::once())
			->method('getUser')
			->willThrowException(new DoesNotExistException('No user'));

		$databaseError = $this->createMock(Exception::class);
		$databaseError->method('getReason')->willReturn(Exception::REASON_SERVER);
		$this->userMapper->expects(self::once())
			->method('insert')
			->willThrowException($databaseError);

		$this->expectException(Exception::class);
		$this->userMapper->getOrCreate(5, 'the-sub');
	}
}
