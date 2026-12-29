<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Migration;

use Closure;
use OCA\Filing\BackgroundJob\Backlog;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

// Folders suggested by AI. Folders that already use AI now include the documents that were there before.
class Version0190Date20261229120000 extends SimpleMigrationStep {
	public function __construct(private IUserConfig $config, private IJobList $jobs) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->getTable('filing_proposals');
		if (!$table->hasColumn('folders')) {
			$table->addColumn('folders', Types::TEXT, ['notnull' => false]);
		}
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		foreach ($this->config->getUserIds('filing') as $uid) {
			foreach ($this->config->getKeys($uid, 'filing') as $key) {
				if (preg_match('/^ai_(\d+)$/D', $key, $match)) {
					$this->jobs->add(Backlog::class, [$uid, (int)$match[1]]);
				}
			}
		}
	}
}
