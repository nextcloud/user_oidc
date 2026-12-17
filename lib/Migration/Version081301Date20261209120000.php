<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Migration;

use Closure;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use NCU\User\Directory\NewDirectoryEntry;
use OC\Repair\Events\RepairWarningEvent;
use OCA\UserOIDC\Db\UserMapper;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Copy the users of this backend into the server's user directory
 *
 * The unique user_id and (provider_id, sub) columns make the external ids of a
 * batch unique.
 */
class Version081301Date20261209120000 extends SimpleMigrationStep {
	private const BATCH_SIZE = 1000;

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

		$lastUserId = null;
		do {
			$qb = $this->db->getQueryBuilder();
			$qb->select('user_id', 'display_name', 'provider_id', 'sub')
				->from('user_oidc')
				->orderBy('user_id', 'ASC')
				->setMaxResults(self::BATCH_SIZE);
			if ($lastUserId !== null) {
				$qb->where($qb->expr()->gt('user_id', $qb->createNamedParameter($lastUserId)));
			}
			$result = $qb->executeQuery();
			$rows = $result->fetchAll();
			$result->closeCursor();

			$entries = [];
			foreach ($rows as $row) {
				$userId = (string)$row['user_id'];
				$lastUserId = $userId;
				if ($userId === '') {
					continue;
				}
				$displayName = (string)$row['display_name'];
				$externalId = $row['provider_id'] === null || $row['sub'] === null
					? UserMapper::uidExternalId($userId)
					: UserMapper::subExternalId((int)$row['provider_id'], (string)$row['sub']);
				$entries[$externalId] = new NewDirectoryEntry(
					externalId: $externalId,
					legacyUid: $userId,
					displayName: $displayName === '' ? null : $displayName,
				);
			}
			if ($entries === []) {
				continue;
			}

			$result = $this->directory->import(UserMapper::BACKEND_ID, array_values($entries));
			foreach ($result->getRenamed() as $entry) {
				$this->warn($output, 'OIDC user "' . $entry->getLegacyUid() . '" only differs by case from another user and now logs in as "' . $entry->getIdentifier() . '"');
			}
			foreach ($result->getConflicts() as $externalId => $holder) {
				$this->reportConflict($output, $entries[$externalId], $holder);
			}
		} while (count($rows) === self::BATCH_SIZE);
	}

	private function reportConflict(IOutput $output, NewDirectoryEntry $entry, ?IDirectoryEntry $holder): void {
		if ($holder !== null && $holder->getBackendId() === UserMapper::BACKEND_ID && $holder->getLegacyUid() === $entry->legacyUid) {
			// copied by an earlier run, possibly re-keyed by a login since
			return;
		}
		if ($holder !== null && $holder->getBackendId() !== UserMapper::BACKEND_ID && $holder->getLegacyUid() === $entry->legacyUid) {
			// the user manager always resolved this user id to the other backend's account
			$output->info('OIDC user "' . $entry->legacyUid . '" belongs to the ' . $holder->getBackendId() . ' backend and is not copied');
			return;
		}
		$this->warn($output, 'OIDC user "' . $entry->legacyUid . '" was not copied to the user directory: its user id or external id is already taken'
			. ($holder === null ? ' by another user of this import' : ' by "' . $holder->getLegacyUid() . '" of the ' . $holder->getBackendId() . ' backend'));
	}

	/**
	 * Warnings of migrations only reach the log, repair warnings are also shown by the updater
	 */
	private function warn(IOutput $output, string $warning): void {
		$output->warning($warning);
		$this->eventDispatcher->dispatchTyped(new RepairWarningEvent($warning));
	}
}
