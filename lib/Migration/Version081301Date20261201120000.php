<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserOIDC\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version081301Date20261201120000 extends SimpleMigrationStep {

	/**
	 * @param IOutput $output
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$schemaChanged = false;

		if ($schema->hasTable('user_oidc_sessions')) {
			$table = $schema->getTable('user_oidc_sessions');
			foreach ($table->getIndexes() as $index) {
				if ($index->isUnique() && $index->hasColumnAtPosition('sid')) {
					$table->dropIndex($index->getName());
					$schemaChanged = true;
				}
			}
			if (!$table->hasIndex('user_oidc_sess_sid_idx')) {
				$table->addIndex(['sid'], 'user_oidc_sess_sid_idx');
				$schemaChanged = true;
			}
		}

		return $schemaChanged ? $schema : null;
	}
}
