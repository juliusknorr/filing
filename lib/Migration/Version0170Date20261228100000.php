<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

// Marks documents that are evaluated again after an upgrade, see Reevaluation.
class Version0170Date20261228100000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		foreach (['filing_proposals', 'filing_documents'] as $name) {
			$table = $schema->getTable($name);
			if (!$table->hasColumn('again')) {
				$table->addColumn('again', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			}
		}
		return $schema;
	}
}
