<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Db;

use OCA\OwnTalkExtensions\Exception\RoomToolException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class StickerPayloads {
	private const TABLE = 'owntalk_sticker_bytes';

	public function __construct(private IDBConnection $db) {
	}

	public function get(string $scope, string $id): string {
		$q = $this->db->getQueryBuilder();
		$q->select('payload')->from(self::TABLE)
			->where($q->expr()->eq('owner_key', $q->createNamedParameter($scope)))
			->andWhere($q->expr()->eq('digest', $q->createNamedParameter($id)));
		$result = $q->executeQuery();
		try {
			$payload = $result->fetchOne();
			if ($payload === false) {
				throw new RoomToolException(404);
			}
			$bytes = is_resource($payload) ? stream_get_contents($payload) : $payload;
			return $bytes;
		} finally {
			$result->closeCursor();
		}
	}

	public function insert(string $scope, string $id, string $bytes): void {
		$q = $this->db->getQueryBuilder();
		$q->insert(self::TABLE)->values([
			'owner_key' => $q->createNamedParameter($scope),
			'digest' => $q->createNamedParameter($id),
			'payload' => $q->createNamedParameter($bytes, IQueryBuilder::PARAM_LOB),
		])->executeStatement();
	}

	public function remove(string $scope, string $id): void {
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)->where($q->expr()->eq('owner_key', $q->createNamedParameter($scope)))
			->andWhere($q->expr()->eq('digest', $q->createNamedParameter($id)))->executeStatement();
	}

	public function deleteAll(): void {
		$this->db->getQueryBuilder()->delete(self::TABLE)->executeStatement();
	}

	public function purge(string $scope): void {
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)->where($q->expr()->eq('owner_key', $q->createNamedParameter($scope)))
			->executeStatement();
	}
}
