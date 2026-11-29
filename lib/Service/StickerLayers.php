<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Service;

use OCA\OwnTalkExtensions\Db\RoomDocuments;
use OCA\OwnTalkExtensions\Db\StickerPayloads;
use OCA\OwnTalkExtensions\Exception\AccessException;
use OCA\OwnTalkExtensions\Exception\RoomToolException;

class StickerLayers {
	public function __construct(
		private RoomDocuments $documents,
		private StickerPayloads $payloads,
		private TalkOcsClient $talk,
	) {
	}

	public function list(string $owner, string $auth, string $room, mixed $targetIds, bool $canWrite): array {
		$items = [];
		foreach (StickerGeometry::targets($targetIds) as $targetId) {
			$layers = $this->documents->read($this->scope($room, $targetId));
			if ($layers === []) {
				continue;
			}
			try {
				$this->talk->visibleMessage($room, $targetId, $auth);
			} catch (AccessException $e) {
				if ($e->reason !== AccessException::NOT_FOUND) {
					throw $e;
				}
				continue;
			}
			foreach ($layers as $item) {
				$items[] = $item + ['canEdit' => $canWrite && $item['authorId'] === $owner];
			}
		}
		return ['items' => $items];
	}

	public function image(string $auth, string $room, mixed $targetId, string $id): array {
		[$scope] = $this->visibleTarget($auth, $room, $targetId, $id);
		$digest = $this->documents->read($scope)[$id]['digest'] ?? throw new RoomToolException(404);
		return ['digest' => $digest, 'png' => base64_encode($this->payloads->get($scope, $digest))];
	}

	public function place(string $owner, string $auth, string $room, mixed $targetId, string $id,
		mixed $digest, mixed $png, mixed $x, mixed $y, mixed $scale, mixed $rotation): array {
		[$scope, $targetId] = $this->visibleTarget($auth, $room, $targetId, $id);
		$position = StickerGeometry::position($x, $y, $scale, $rotation);
		if (!is_string($digest) || !preg_match('/^[0-9a-f]{64}$/D', $digest) || !is_string($png)) {
			throw new RoomToolException(422);
		}
		$bytes = StickerImage::decode($digest, $png);
		$after = $this->documents->change($scope, null, $id, [$owner, $digest, $position],
			function (array $layers) use ($scope, $id, $targetId, $digest, $owner, $position, $bytes) {
				if (count($layers) >= StickerGeometry::MAX_PER_TARGET) {
					throw new RoomToolException(422);
				}
				if (!in_array($digest, array_column($layers, 'digest'), true)) {
					$this->payloads->insert($scope, $digest, $bytes);
				}
				$layers[$id] = compact('id', 'targetId', 'digest') + ['authorId' => $owner, 'createdAt' => time()] + $position;
				return $layers;
			});
		// Replaying the original upload must preserve later moves and removals.
		$item = $after[$id] ?? throw new RoomToolException(404);
		return $item + ['canEdit' => true];
	}

	public function move(string $owner, string $auth, string $room, mixed $targetId, string $id,
		mixed $x, mixed $y, mixed $scale, mixed $rotation): array {
		[$scope] = $this->visibleTarget($auth, $room, $targetId, $id);
		$position = StickerGeometry::position($x, $y, $scale, $rotation);
		$after = $this->documents->change($scope, null, null, [], function (array $layers) use ($owner, $id, $position) {
			$item = $layers[$id] ?? throw new RoomToolException(404);
			$this->requireAuthor($owner, $item);
			$layers[$id] = array_replace($item, $position);
			return $layers;
		});
		return $after[$id] + ['canEdit' => true];
	}

	public function remove(string $owner, string $auth, string $room, mixed $targetId, string $id): object {
		[$scope] = $this->visibleTarget($auth, $room, $targetId, $id);
		if (!isset($this->documents->read($scope)[$id])) {
			return new \stdClass();
		}
		$this->documents->change($scope, null, null, [], function (array $layers) use ($scope, $owner, $id) {
			$item = $layers[$id] ?? null;
			if ($item !== null) {
				$this->requireAuthor($owner, $item);
				unset($layers[$id]);
				if (!in_array($item['digest'], array_column($layers, 'digest'), true)) {
					$this->payloads->remove($scope, $item['digest']);
				}
			}
			return $layers;
		});
		return new \stdClass();
	}

	private function scope(string $room, int $targetId): string {
		return RoomDocuments::key('stickerLayers', $room, (string)$targetId);
	}

	private function visibleTarget(string $auth, string $room, mixed $targetId, string $id): array {
		$targetId = StickerGeometry::positiveId($targetId);
		if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $id)) {
			throw new RoomToolException(400);
		}
		$this->talk->visibleMessage($room, $targetId, $auth);
		return [$this->scope($room, $targetId), $targetId];
	}

	private function requireAuthor(string $owner, array $item): void {
		if ($item['authorId'] !== $owner) {
			throw new RoomToolException(403);
		}
	}
}
