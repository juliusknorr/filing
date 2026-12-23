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

// Existing rows start with due = 0. The worker fills the new columns from the stored text, without OCR.
class Version0140Date20261223210000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->getTable('filing_documents');
		if ($table->hasColumn('due')) {
			return null;
		}
		$table->addColumn('due', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		foreach (['folder' => 4000, 'name' => 250, 'sender' => 160, 'kind' => 160, 'doc_date' => 10] as $name => $length) {
			$table->addColumn($name, Types::STRING, ['length' => $length, 'notnull' => false, 'default' => '']);
		}
		foreach (['tags', 'terms'] as $name) {
			$table->addColumn($name, Types::TEXT, ['notnull' => false]);
		}
		$table->addIndex(['user_id', 'due', 'id'], 'filing_doc_due');
		$table->addIndex(['file_id'], 'filing_doc_file');
		return $schema;
	}
}
