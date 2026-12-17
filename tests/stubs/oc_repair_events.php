<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Repair\Events;

use OCP\EventDispatcher\Event;

class RepairWarningEvent extends Event {
	public function __construct(
		private string $message,
	) {
	}

	public function getMessage(): string {
		return $this->message;
	}
}
