<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use OCA\UserOIDC\Db\Session;
use OCA\UserOIDC\Db\SessionMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

class SessionMapperTest extends TestCase {

	private const ISS = 'https://session-mapper-test.example.com';

	private IDBConnection $db;
	private SessionMapper $sessionMapper;

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->sessionMapper = Server::get(SessionMapper::class);
		$this->deleteRows();
	}

	protected function tearDown(): void {
		$this->deleteRows();
		parent::tearDown();
	}

	public function testKeepsEveryNextcloudSessionOfTheSameSid(): void {
		$this->createSession('idp-sid', 'alice', 1, 'nc-session-clearnet');
		$this->createSession('idp-sid', 'alice', 2, 'nc-session-onion');

		$sessions = $this->sessionMapper->findSessionsBySid('idp-sid', 'alice', self::ISS);

		$this->assertSame(['nc-session-clearnet', 'nc-session-onion'], $this->getNcSessionIds($sessions));
	}

	public function testUpdatesTheRowOfTheSameNextcloudSession(): void {
		$this->createSession('idp-sid-old', 'alice', 1, 'nc-session');
		$this->createSession('idp-sid-new', 'alice', 2, 'nc-session');

		$this->assertSame([], $this->sessionMapper->findSessionsBySid('idp-sid-old', 'alice', self::ISS));
		$sessions = $this->sessionMapper->findSessionsBySid('idp-sid-new', 'alice', self::ISS);
		$this->assertCount(1, $sessions);
		$this->assertSame(2, $sessions[0]->getAuthtokenId());
	}

	public function testFallbackSidKeepsTheSessionsOfEveryUser(): void {
		$this->createSession('fallback-sid', 'alice', 1, 'nc-session-alice-1');
		$this->createSession('fallback-sid', 'alice', 2, 'nc-session-alice-2');
		$this->createSession('fallback-sid', 'bob', 3, 'nc-session-bob');

		$this->assertSame(
			['nc-session-alice-1', 'nc-session-alice-2'],
			$this->getNcSessionIds($this->sessionMapper->findSessionsBySubAndIss('alice', self::ISS)),
		);
		$this->assertSame(
			['nc-session-bob'],
			$this->getNcSessionIds($this->sessionMapper->findSessionsBySid('fallback-sid', 'bob', self::ISS)),
		);
	}

	private function createSession(string $sid, string $sub, int $authTokenId, string $ncSessionId): void {
		$this->sessionMapper->createOrUpdateSession($sid, $sub, self::ISS, $authTokenId, $ncSessionId, 'id-token', $sub, 1);
	}

	/**
	 * @param Session[] $sessions
	 * @return string[]
	 */
	private function getNcSessionIds(array $sessions): array {
		$ncSessionIds = array_map(static fn (Session $session) => $session->getNcSessionId(), $sessions);
		sort($ncSessionIds);
		return $ncSessionIds;
	}

	private function deleteRows(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('user_oidc_sessions')
			->where($qb->expr()->eq('iss', $qb->createNamedParameter(self::ISS, IQueryBuilder::PARAM_STR)))
			->executeStatement();
	}
}
