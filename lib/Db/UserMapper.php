<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Db;

use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use OCA\UserOIDC\AppInfo\Application;
use OCA\UserOIDC\Service\LocalIdService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;

/**
 * Stores the users of this backend in the server's user directory
 *
 * A user provisioned from an OIDC provider is keyed by its provider and sub.
 * ID4me users and users provisioned before the sub was stored are keyed by
 * their user id instead, see {@see self::uidExternalId()}.
 *
 * When another backend already owns the user id this backend would use,
 * that account is used instead of creating one here.
 */
class UserMapper {
	public const BACKEND_ID = Application::APP_ID;

	public function __construct(
		private IUserDirectory $directory,
		private LocalIdService $idService,
		private IConfig $config,
	) {
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function getUser(string $uid): User {
		$entry = $this->directory->getByUid($uid);
		if ($entry === null || $entry->getBackendId() !== self::BACKEND_ID || $entry->getUid() !== $uid) {
			throw new DoesNotExistException('No OIDC user ' . $uid);
		}
		return User::fromEntry($entry);
	}

	/**
	 * @return list<User>
	 */
	public function find(string $search, ?int $limit = null, ?int $offset = null): array {
		return array_map(
			static fn (IDirectoryEntry $entry): User => User::fromEntry($entry),
			$this->directory->search(self::BACKEND_ID, $search, $limit, $offset, $this->matchEmail()),
		);
	}

	/**
	 * @return array<string, string>
	 */
	public function findDisplayNames(string $search, ?int $limit = null, ?int $offset = null): array {
		return self::toDisplayNames($this->directory->search(self::BACKEND_ID, $search, $limit, $offset, $this->matchEmail()));
	}

	public function userExists(string $uid): bool {
		try {
			$this->getUser($uid);
			return true;
		} catch (DoesNotExistException) {
			return false;
		}
	}

	/**
	 * @param non-empty-string $sub
	 * @param-out bool $created whether a new user was inserted
	 */
	public function getOrCreate(int $providerId, string $sub, bool $id4me = false, ?bool &$created = null): User {
		$created = false;
		$storedSub = strlen($sub) > 256 ? hash('sha256', $sub) : $sub;

		// ID4me authority ids and OIDC provider ids are separate sequences that
		// overlap, so ID4me accounts never get a (provider_id, sub) key
		if (!$id4me) {
			$entry = $this->directory->getByExternalId(self::BACKEND_ID, self::subExternalId($providerId, $storedSub));
			if ($entry !== null) {
				return User::fromEntry($entry);
			}
		}

		$userId = $this->idService->getId($providerId, $sub, $id4me);
		if (strlen($userId) > 64) {
			$userId = hash('sha256', $userId);
		}

		$entry = $this->directory->getByUid($userId);
		if ($entry !== null && $entry->getBackendId() !== self::BACKEND_ID) {
			return new User($entry->getUid(), null);
		}
		if ($entry !== null && $entry->getUid() === $userId) {
			if (!$id4me && $entry->getExternalId() === self::uidExternalId($userId)) {
				// accounts provisioned before the sub was stored take the fast path above from now on
				$entry = $this->directory->reassign(self::BACKEND_ID, $entry, self::BACKEND_ID, self::subExternalId($providerId, $storedSub));
			}
			return User::fromEntry($entry);
		}

		// throws when this backend has a user whose id only differs by case
		$externalId = $id4me ? self::uidExternalId($userId) : self::subExternalId($providerId, $storedSub);
		$user = User::fromEntry($this->directory->assign(self::BACKEND_ID, $externalId, $userId));
		$created = true;
		return $user;
	}

	/**
	 * Store the display name of this backend's user; users of other backends are left alone
	 */
	public function update(User $user): User {
		$entry = $user->getEntry();
		if ($entry === null) {
			return $user;
		}
		$displayName = $user->getDisplayName();
		return User::fromEntry($this->directory->setDisplayName(self::BACKEND_ID, $entry, $displayName === '' ? null : $displayName));
	}

	public function delete(User $user): void {
		$entry = $user->getEntry();
		if ($entry !== null) {
			$this->directory->unassign(self::BACKEND_ID, $entry);
		}
	}

	public function countUsers(): int {
		return $this->directory->count(self::BACKEND_ID);
	}

	/**
	 * @return array<string, string>
	 */
	public function searchKnownUsersByDisplayName(string $searcher, string $pattern, ?int $limit = null, ?int $offset = null): array {
		return self::toDisplayNames($this->directory->searchKnownUsers(self::BACKEND_ID, $searcher, $pattern, $limit, $offset));
	}

	/**
	 * External id of a user provisioned from an OIDC provider
	 */
	public static function subExternalId(int $providerId, string $storedSub): string {
		$externalId = $providerId . ':' . $storedSub;
		return strlen($externalId) > 255 ? hash('sha256', $externalId) : $externalId;
	}

	/**
	 * External id of an ID4me user, or of a user provisioned before the sub was stored
	 */
	public static function uidExternalId(string $userId): string {
		return 'uid:' . $userId;
	}

	private function matchEmail(): bool {
		$oidcSystemConfig = $this->config->getSystemValue('user_oidc', []);
		return !isset($oidcSystemConfig['user_search_match_emails']) || $oidcSystemConfig['user_search_match_emails'] === true;
	}

	/**
	 * @param list<IDirectoryEntry> $entries
	 * @return array<string, string>
	 */
	private static function toDisplayNames(array $entries): array {
		$displayNames = [];
		foreach ($entries as $entry) {
			$displayNames[$entry->getUid()] = $entry->getDisplayName() ?? '';
		}
		return $displayNames;
	}
}
