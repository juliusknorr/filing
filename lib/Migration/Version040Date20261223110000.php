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

class Version040Date20261223110000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->getTable('filing_history');
		if ($table->hasColumn('phase')) {
			return null;
		}
		$table->addColumn('phase', Types::STRING, ['length' => 16, 'notnull' => true, 'default' => 'done']);
		$table->addColumn('automatic', Types::INTEGER, ['notnull' => true, 'default' => 0]);
		$table->addIndex(['phase', 'created_at'], 'filing_pending');
		return $schema;
	}
}
