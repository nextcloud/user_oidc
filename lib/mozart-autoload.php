<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Mozart generates its own autoloader for vendored `files` entries
// (e.g. the prefixed trigger_deprecation shim); nothing else requires it.
$mozartAutoload = __DIR__ . '/Vendor/autoload.php';
if (file_exists($mozartAutoload)) {
	require_once $mozartAutoload;
}
