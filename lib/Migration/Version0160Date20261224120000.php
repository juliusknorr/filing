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

// Queue and results of the optional background classification, see Classifier.
class Version0160Date20261224120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('filing_proposals')) {
			return null;
		}
		$table = $schema->createTable('filing_proposals');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['length' => 64, 'notnull' => true]);
		$table->addColumn('folder_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('state', Types::STRING, ['length' => 16, 'notnull' => true]);
		$table->addColumn('due', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('attempts', Types::INTEGER, ['notnull' => true, 'default' => 0]);
		$table->addColumn('generation', Types::STRING, ['length' => 32, 'notnull' => true]);
		$table->addColumn('nonce', Types::STRING, ['length' => 32, 'notnull' => false]);
		$table->addColumn('task_id', Types::BIGINT, ['notnull' => false]);
		$table->addColumn('revision', Types::STRING, ['length' => 64, 'notnull' => false]);
		$table->addColumn('category', Types::STRING, ['length' => 16, 'notnull' => false]);
		$table->addColumn('title', Types::STRING, ['length' => 255, 'notnull' => false]);
		$table->addColumn('sender', Types::STRING, ['length' => 160, 'notnull' => false]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['file_id', 'user_id'], 'filing_prop_file');
		$table->addIndex(['state', 'due', 'user_id'], 'filing_prop_due');
		$table->addIndex(['user_id', 'folder_id', 'state'], 'filing_prop_folder');
		$table->addIndex(['folder_id'], 'filing_prop_parent');
		$table->addIndex(['task_id'], 'filing_prop_task');
		return $schema;
	}
}
