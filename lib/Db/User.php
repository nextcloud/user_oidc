<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Db;

use NCU\User\Directory\IDirectoryEntry;

/**
 * A user of this backend, stored in the server's user directory, or the
 * account of another backend owning the user id this backend would use
 */
class User {
	private string $displayName;

	/**
	 * @param ?IDirectoryEntry $entry null when another backend owns the user
	 */
	public function __construct(
		private string $userId,
		private ?IDirectoryEntry $entry,
	) {
		$this->displayName = $entry?->getDisplayName() ?? '';
	}

	public static function fromEntry(IDirectoryEntry $entry): self {
		return new self($entry->getLegacyUid(), $entry);
	}

	/**
	 * The directory entry of this backend's user, or null when another backend owns the user
	 */
	public function getEntry(): ?IDirectoryEntry {
		return $this->entry;
	}

	public function getUserId(): string {
		return $this->userId;
	}

	public function getDisplayName(): string {
		return $this->displayName;
	}

	/**
	 * Only stored once passed to {@see UserMapper::update()}
	 */
	public function setDisplayName(string $displayName): void {
		$this->displayName = $displayName;
	}
}
