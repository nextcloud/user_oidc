<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Db;

use DateTime;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Security\ICrypto;

/**
 * @extends QBMapper<Session>
 */
class SessionMapper extends QBMapper {
	public function __construct(
		IDBConnection $db,
		private ICrypto $crypto,
	) {
		parent::__construct($db, 'user_oidc_sessions', Session::class);
	}

	/**
	 * @param int $id
	 * @return Session
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function getSession(int $id): Session {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
			);

		return $this->findEntity($qb);
	}

	/**
	 * Find sessions by sub and iss
	 *
	 * @param string $sub
	 * @param string $iss
	 * @return Session[]
	 * @throws Exception
	 */
	public function findSessionsBySubAndIss(string $sub, string $iss): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('sub', $qb->createNamedParameter($sub, IQueryBuilder::PARAM_STR))
			)
			->andWhere(
				$qb->expr()->eq('iss', $qb->createNamedParameter($iss, IQueryBuilder::PARAM_STR))
			);

		return $this->findEntities($qb);
	}

	/**
	 * Find sessions by sid and optionally sub and iss
	 *
	 * @param string $sid
	 * @param string|null $sub
	 * @param string|null $iss
	 * @return Session[]
	 * @throws Exception
	 */
	public function findSessionsBySid(string $sid, ?string $sub = null, ?string $iss = null): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('sid', $qb->createNamedParameter($sid, IQueryBuilder::PARAM_STR))
			);
		if ($sub !== null) {
			$qb->andWhere(
				$qb->expr()->eq('sub', $qb->createNamedParameter($sub, IQueryBuilder::PARAM_STR))
			);
		}
		if ($iss !== null) {
			$qb->andWhere(
				$qb->expr()->eq('iss', $qb->createNamedParameter($iss, IQueryBuilder::PARAM_STR))
			);
		}

		return $this->findEntities($qb);
	}

	/**
	 * @param string $ncSessionId
	 * @return Session
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function findSessionByNcSessionId(string $ncSessionId): Session {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('nc_session_id', $qb->createNamedParameter($ncSessionId, IQueryBuilder::PARAM_STR))
			);

		return $this->findEntity($qb);
	}

	/**
	 * @param int $authTokenId
	 * @param string $userId
	 * @return Session
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function getSessionByAuthTokenAndUid(int $authTokenId, string $userId): Session {
		$qb = $this->db->getQueryBuilder();

		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->eq('authtoken_id', $qb->createNamedParameter($authTokenId, IQueryBuilder::PARAM_INT))
			)
			->andWhere(
				$qb->expr()->eq('user_id', $qb->createNamedParameter($userId, IQueryBuilder::PARAM_STR))
			);

		return $this->findEntity($qb);
	}

	/**
	 * @param string $ncSessionId
	 * @return int
	 * @throws Exception
	 */
	public function deleteFromNcSessionId(string $ncSessionId): int {
		$qb = $this->db->getQueryBuilder();

		$qb->delete($this->getTableName())
			->where(
				$qb->expr()->eq('nc_session_id', $qb->createNamedParameter($ncSessionId, IQueryBuilder::PARAM_STR))
			);
		return $qb->executeStatement();
	}

	/**
	 * @param int $minCreationTimestamp
	 * @throws Exception
	 */
	public function cleanupSessions(int $minCreationTimestamp): void {
		$qb = $this->db->getQueryBuilder();

		$qb->delete($this->getTableName())
			->where(
				$qb->expr()->lt('created_at', $qb->createNamedParameter($minCreationTimestamp, IQueryBuilder::PARAM_INT))
			);
		$qb->executeStatement();
	}

	/**
	 * Create or update a Nextcloud Oidc session
	 *
	 * There is one row per Nextcloud session (unique "nc_session_id"). Several Nextcloud sessions can share
	 * the same IdP session (sid), for example when the same browser logs in on several Nextcloud hostnames,
	 * or when the IdP does not provide a sid at all ("fallback-sid"). Each of them gets its own row so a
	 * back-channel logout can end all of them.
	 * If a row already exists for this Nextcloud session, it is updated.
	 *
	 * @param string $sid
	 * @param string $sub
	 * @param string $iss
	 * @param int $authtokenId
	 * @param string $ncSessionId
	 * @param string $idToken
	 * @param string $userId
	 * @param int $providerId
	 * @param bool $idpSessionClosed
	 * @return Session|null
	 * @throws Exception
	 */
	public function createOrUpdateSession(
		string $sid, string $sub, string $iss, int $authtokenId, string $ncSessionId,
		string $idToken, string $userId, int $providerId, bool $idpSessionClosed = false,
	): ?Session {
		$createdAt = (new DateTime())->getTimestamp();

		try {
			$existingSession = $this->findSessionByNcSessionId($ncSessionId);
			$existingSession->setSid($sid);
			$existingSession->setSub($sub);
			$existingSession->setIss($iss);
			$existingSession->setAuthtokenId($authtokenId);
			$existingSession->setNcSessionId($ncSessionId);
			$existingSession->setCreatedAt($createdAt);
			$existingSession->setIdToken($this->crypto->encrypt($idToken));
			$existingSession->setUserId($userId);
			$existingSession->setProviderId($providerId);
			$existingSession->setIdpSessionClosed($idpSessionClosed ? 1 : 0);
			return $this->update($existingSession);
		} catch (MultipleObjectsReturnedException $e) {
			// this can't happen
			return null;
		} catch (DoesNotExistException $e) {
		}

		$session = new Session();
		$session->setSid($sid);
		$session->setSub($sub);
		$session->setIss($iss);
		$session->setAuthtokenId($authtokenId);
		$session->setNcSessionId($ncSessionId);
		$session->setCreatedAt($createdAt);
		$session->setIdToken($this->crypto->encrypt($idToken));
		$session->setUserId($userId);
		$session->setProviderId($providerId);
		$session->setIdpSessionClosed($idpSessionClosed ? 1 : 0);
		return $this->insert($session);
	}
}
