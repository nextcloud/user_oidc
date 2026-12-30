<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Migration;

use Closure;
use NCU\User\Directory\AlreadyAssignedException;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use OC\Repair\Events\RepairWarningEvent;
use OCA\UserOIDC\Db\UserMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Copy the users of this backend into the server's user directory
 */
class Version081301Date20261209120000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
		private IUserDirectory $directory,
		private IEventDispatcher $eventDispatcher,
	) {
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		if (!$this->db->tableExists('user_oidc')) {
			return;
		}

		$this->copyUsersWithSub();
		$this->copyUsersWithoutSub();
		$this->copyUsersWithLongSub();
		foreach ($this->directory->getUnassigned(UserMapper::BACKEND_ID, $this->getSource(), 'user_id') as $userId => $holder) {
			$this->reportSkipped($output, $userId, $holder);
		}
	}

	private function getSource(): IQueryBuilder {
		return $this->db->getQueryBuilder()->from('user_oidc');
	}

	/**
	 * Uses the external ids of {@see UserMapper::subExternalId()}
	 */
	private function copyUsersWithSub(): void {
		$source = $this->getSource();
		$externalId = $this->getSubExternalId($source);
		$source->where($source->expr()->isNotNull('provider_id'))
			->andWhere($source->expr()->isNotNull('sub'))
			->andWhere($source->expr()->lte($source->func()->octetLength($externalId), $source->createNamedParameter(255, IQueryBuilder::PARAM_INT)));
		$this->directory->importFrom(UserMapper::BACKEND_ID, $source, uid: 'user_id', externalId: $externalId, displayName: 'display_name');
	}

	/**
	 * Uses the external ids of {@see UserMapper::uidExternalId()}
	 */
	private function copyUsersWithoutSub(): void {
		$source = $this->getSource();
		$source->where($source->expr()->orX($source->expr()->isNull('provider_id'), $source->expr()->isNull('sub')));
		$externalId = $source->func()->concat($source->expr()->literal('uid:'), 'user_id');
		$this->directory->importFrom(UserMapper::BACKEND_ID, $source, uid: 'user_id', externalId: $externalId, displayName: 'display_name');
	}

	/**
	 * External ids longer than the column are hashed, which SQL can't do on all databases
	 */
	private function copyUsersWithLongSub(): void {
		$select = $this->getSource();
		$select->select('user_id', 'display_name', 'provider_id', 'sub')
			->where($select->expr()->gt($select->func()->octetLength($this->getSubExternalId($select)), $select->createNamedParameter(255, IQueryBuilder::PARAM_INT)));
		$result = $select->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		foreach ($rows as $row) {
			$displayName = (string)$row['display_name'];
			try {
				$this->directory->assign(
					UserMapper::BACKEND_ID,
					UserMapper::subExternalId((int)$row['provider_id'], (string)$row['sub']),
					(string)$row['user_id'],
					$displayName === '' ? null : $displayName,
				);
			} catch (AlreadyAssignedException) {
				// copied by an earlier run, or reported as skipped
			}
		}
	}

	private function getSubExternalId(IQueryBuilder $source): IQueryFunction {
		return $source->func()->concat('provider_id', $source->expr()->literal(':'), 'sub');
	}

	/**
	 * @param ?IDirectoryEntry $holder the user having the user id or login name, case-insensitively
	 */
	private function reportSkipped(IOutput $output, string $uid, ?IDirectoryEntry $holder): void {
		if ($holder?->getUid() === $uid) {
			$output->info('OIDC user "' . $uid . '" belongs to the ' . $holder->getBackendId() . ' backend and is not copied');
			return;
		}
		$reason = $holder === null
			? 'its external id is already used by another user'
			: 'it conflicts with user "' . $holder->getUid() . '" of the ' . $holder->getBackendId() . ' user backend';
		$this->warn($output, 'OIDC user "' . $uid . '" was not copied: ' . $reason);
	}

	/**
	 * Warnings of migrations only reach the log, repair warnings are also shown by the updater
	 */
	private function warn(IOutput $output, string $message): void {
		$output->warning($message);
		$this->eventDispatcher->dispatchTyped(new RepairWarningEvent($message));
	}
}
