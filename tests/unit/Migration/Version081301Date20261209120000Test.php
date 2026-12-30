<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use NCU\User\Directory\IUserDirectory;
use OCA\UserOIDC\Db\UserMapper;
use OCA\UserOIDC\Migration\Version081301Date20261209120000;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\TestCase;

class Version081301Date20261209120000Test extends TestCase {
	private const OTHER_BACKEND = 'user_oidc_migration_test_backend';

	private IDBConnection $db;
	private IUserDirectory $directory;
	/** @var list<string> */
	private array $userIds = [];

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->directory = Server::get(IUserDirectory::class);
	}

	protected function tearDown(): void {
		foreach ($this->userIds as $userId) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('user_oidc')
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->executeStatement();
			$entry = $this->directory->getByUid($userId);
			if ($entry !== null) {
				$this->directory->unassign($entry->getBackendId(), $entry);
			}
		}
		parent::tearDown();
	}

	private function insertUser(string $userId, ?int $providerId, ?string $sub, string $displayName = ''): void {
		$this->userIds[] = $userId;
		$qb = $this->db->getQueryBuilder();
		$qb->insert('user_oidc')
			->values([
				'user_id' => $qb->createNamedParameter($userId),
				'display_name' => $qb->createNamedParameter($displayName),
				'provider_id' => $qb->createNamedParameter($providerId, $providerId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
				'sub' => $qb->createNamedParameter($sub),
			])
			->executeStatement();
	}

	/**
	 * @return array{info: list<string>, warning: list<string>}
	 */
	private function runMigration(): array {
		$messages = ['info' => [], 'warning' => []];
		$output = $this->createMock(IOutput::class);
		foreach (array_keys($messages) as $level) {
			$output->method($level)->willReturnCallback(function (string $message) use (&$messages, $level): void {
				if (stripos($message, '"oidcmig_') !== false) {
					$messages[$level][] = $message;
				}
			});
		}
		$migration = new Version081301Date20261209120000($this->db, $this->directory, $this->createMock(IEventDispatcher::class));
		$migration->postSchemaChange($output, fn () => $this->createMock(ISchemaWrapper::class), []);
		return $messages;
	}

	public function testCopiesUsersWithTheExternalIdsUsedAtLogin(): void {
		$longSub = str_repeat('s', 253);
		$this->insertUser('oidcmig_alice', 1234, 'Sub-Alice', 'Alice');
		$this->insertUser('oidcmig_legacy', null, null);
		$this->insertUser('oidcmig_long', 1234, $longSub, 'Long');

		$this->assertSame(['info' => [], 'warning' => []], $this->runMigration());
		$this->assertSame(['info' => [], 'warning' => []], $this->runMigration());

		$alice = $this->directory->getByExternalId(UserMapper::BACKEND_ID, UserMapper::subExternalId(1234, 'Sub-Alice'));
		$this->assertSame('oidcmig_alice', $alice?->getUid());
		$this->assertSame('Alice', $alice?->getDisplayName());
		$legacy = $this->directory->getByExternalId(UserMapper::BACKEND_ID, UserMapper::uidExternalId('oidcmig_legacy'));
		$this->assertSame('oidcmig_legacy', $legacy?->getUid());
		$this->assertNull($legacy?->getDisplayName());
		$long = $this->directory->getByExternalId(UserMapper::BACKEND_ID, UserMapper::subExternalId(1234, $longSub));
		$this->assertSame('oidcmig_long', $long?->getUid());
	}

	public function testSkipsTakenUserIds(): void {
		$this->directory->assign(self::OTHER_BACKEND, 'other-1', 'oidcmig_other');
		$this->directory->assign(self::OTHER_BACKEND, 'other-2', 'oidcmig_case');
		$this->insertUser('oidcmig_other', 1234, 'sub-other');
		$this->insertUser('Oidcmig_case', 1234, 'sub-case');
		$this->userIds[] = 'oidcmig_case';

		$this->assertSame([
			'info' => ['OIDC user "oidcmig_other" belongs to the ' . self::OTHER_BACKEND . ' backend and is not copied'],
			'warning' => ['OIDC user "Oidcmig_case" was not copied: it conflicts with user "oidcmig_case" of the ' . self::OTHER_BACKEND . ' user backend'],
		], $this->runMigration());
		$this->assertNull($this->directory->getByExternalId(UserMapper::BACKEND_ID, UserMapper::subExternalId(1234, 'sub-case')));
	}
}
