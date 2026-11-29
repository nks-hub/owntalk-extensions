<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version9000Date20261129000100 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('owntalk_sticker_bytes')) {
			return null;
		}
		$table = $schema->createTable('owntalk_sticker_bytes');
		$table->addColumn('owner_key', Types::STRING, ['length' => 64]);
		$table->addColumn('digest', Types::STRING, ['length' => 64]);
		$table->addColumn('payload', Types::BLOB, ['length' => 2097152]);
		$table->setPrimaryKey(['owner_key', 'digest'], 'ot_sticker_bytes_pk');
		return $schema;
	}
}
