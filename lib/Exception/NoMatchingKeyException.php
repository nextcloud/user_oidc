<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Exception;

use RuntimeException;

/**
 * Thrown when a JWKS contains no key matching the token's alg/kid pair,
 * e.g. when the provider rotated its signing key and the cached JWKS is stale.
 */
class NoMatchingKeyException extends RuntimeException {
}
