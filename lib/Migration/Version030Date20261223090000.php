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

class Version030Date20261223090000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('filing_history')) {
			return null;
		}
		$table = $schema->createTable('filing_history');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['length' => 64, 'notnull' => true]);
		foreach (['file_id', 'created_at', 'reverses'] as $name) {
			$table->addColumn($name, Types::BIGINT, ['notnull' => true]);
		}
		foreach (['source_path', 'target_path', 'revision'] as $name) {
			$table->addColumn($name, Types::TEXT, ['notnull' => true]);
		}
		$table->setPrimaryKey(['id']);
		$table->addIndex(['user_id', 'id'], 'filing_hist_user');
		$table->addIndex(['user_id', 'file_id', 'id'], 'filing_hist_file');
		return $schema;
	}
}
