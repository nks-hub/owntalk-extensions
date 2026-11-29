<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Service;

use OCA\OwnTalkExtensions\Db\RoomDocuments;
use OCA\OwnTalkExtensions\Exception\RoomToolException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class StickerLibrary {
	private const TABLE = 'owntalk_sticker_bytes';
	public const MAX_ITEMS = 96;
	public const MAX_TOTAL = 32 * 1024 * 1024;

	public function __construct(private IDBConnection $db, private RoomDocuments $documents) {
	}

	private function scope(string $owner): string {
		return RoomDocuments::key('stickerLibrary', $owner);
	}

	private function checkId(string $id): void {
		if (!preg_match('/^[a-f0-9]{64}$/D', $id)) {
			throw new RoomToolException(422);
		}
	}

	public function list(string $owner): array {
		$items = [];
		foreach ($this->documents->read($this->scope($owner)) as $id => $size) {
			$items[] = ['id' => $id, 'size' => $size];
		}
		return ['items' => $items];
	}

	public function get(string $owner, string $id): array {
		$this->checkId($id);
		$q = $this->db->getQueryBuilder();
		$q->select('payload')->from(self::TABLE)
			->where($q->expr()->eq('owner_key', $q->createNamedParameter($this->scope($owner))))
			->andWhere($q->expr()->eq('digest', $q->createNamedParameter($id)));
		$result = $q->executeQuery();
		try {
			$payload = $result->fetchOne();
			if ($payload === false) {
				throw new RoomToolException(404);
			}
			$bytes = is_resource($payload) ? stream_get_contents($payload) : $payload;
			return ['id' => $id, 'size' => strlen($bytes), 'png' => base64_encode($bytes)];
		} finally {
			$result->closeCursor();
		}
	}

	public function put(string $owner, string $id, string $encoded, ?string $operationId = null): array {
		$this->checkId($id);
		if ($operationId !== null) {
			PersonalRoomDocuments::uuid($operationId);
		}
		$bytes = StickerImage::decode($id, $encoded);
		$size = strlen($bytes);
		$scope = $this->scope($owner);
		// The index lock serializes quota checks with inserts/deletes on all
		// devices. The bytes and the index commit in the same DB transaction.
		$after = $this->documents->change($scope, $owner, $operationId, ['put', $id], function (array $index) use ($scope, $id, $size, $bytes) {
			if (isset($index[$id])) {
				return $index;
			}
			if (count($index) >= self::MAX_ITEMS || array_sum($index) + $size > self::MAX_TOTAL) {
				throw new RoomToolException(413);
			}
			$q = $this->db->getQueryBuilder();
			$q->insert(self::TABLE)->values([
				'owner_key' => $q->createNamedParameter($scope),
				'digest' => $q->createNamedParameter($id),
				'payload' => $q->createNamedParameter($bytes, IQueryBuilder::PARAM_LOB),
			])->executeStatement();
			$index[$id] = $size;
			return $index;
		});
		$result = ['id' => $id, 'size' => $size];
		if ($operationId !== null) {
			$result['saved'] = isset($after[$id]);
		}
		return $result;
	}

	public function remove(string $owner, string $id, ?string $operationId = null): array|object {
		$this->checkId($id);
		$scope = $this->scope($owner);
		if ($operationId !== null) {
			PersonalRoomDocuments::uuid($operationId);
		}
		$after = $this->documents->change($scope, $owner, $operationId, ['delete', $id], function (array $index) use ($scope, $id) {
			$q = $this->db->getQueryBuilder();
			$q->delete(self::TABLE)->where($q->expr()->eq('owner_key', $q->createNamedParameter($scope)))
				->andWhere($q->expr()->eq('digest', $q->createNamedParameter($id)))->executeStatement();
			unset($index[$id]);
			return $index;
		});
		return $operationId === null ? new \stdClass() : ['saved' => isset($after[$id])];
	}

	public function purgeOwner(string $owner): void {
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)->where($q->expr()->eq('owner_key', $q->createNamedParameter($this->scope($owner))))
			->executeStatement();
	}
}
