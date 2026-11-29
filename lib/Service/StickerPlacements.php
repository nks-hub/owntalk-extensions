<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Service;

use OCA\OwnTalkExtensions\Db\RoomDocuments;
use OCA\OwnTalkExtensions\Exception\AccessException;
use OCA\OwnTalkExtensions\Exception\RoomToolException;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;

final class StickerPlacements {
	public const MAX_TARGETS = 25;
	public const MAX_PER_TARGET = 12;

	private const MAX_BYTES = 2 * 1024 * 1024;
	private const MAX_EDGE = 1024;

	public function __construct(
		private RoomDocuments $documents,
		private TalkOcsClient $talk,
		private PhotoFileAccess $files,
	) {
	}

	public function list(string $owner, string $auth, string $room, mixed $targetIds, bool $canWrite): array {
		$items = [];
		foreach ($this->targets($targetIds) as $targetId) {
			$placements = $this->documents->read($this->scope($room, $targetId));
			if ($placements === []) {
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

			foreach ($placements as $placement) {
				try {
					[$author, $fileId] = $this->imageReply($room, $auth, $placement['messageId'], $targetId);
					if ($placement['author'] !== $author || $placement['fileId'] !== $fileId) {
						continue;
					}
					[, $filePath, $etag] = $this->imageFile($owner, $fileId);
					if ($placement['etag'] !== $etag) {
						continue;
					}
				} catch (AccessException|RoomToolException $e) {
					$status = $e instanceof AccessException ? $e->httpStatus() : $e->status;
					if ($status !== 404) {
						throw $e;
					}
					continue;
				}
				$items[] = $this->expose($placement, $filePath, $canWrite && $author === $owner);
			}
		}
		return ['items' => $items];
	}

	public function place(string $owner, string $auth, string $room, mixed $messageId, mixed $targetId,
		mixed $x, mixed $y, mixed $scale, mixed $rotation): array {
		[$messageId, $targetId] = $this->placementIds($messageId, $targetId);
		$x = $this->number($x, 0, 1);
		$y = $this->number($y, 0, 1);
		$scale = $this->number($scale, 0.05, 1);
		$rotation = $this->number($rotation, -180, 180);
		$this->talk->visibleMessage($room, $targetId, $auth);
		[$author, $fileId] = $this->imageReply($room, $auth, $messageId, $targetId);
		if ($author !== $owner) {
			throw new RoomToolException(403);
		}

		[$file, $filePath, $etag] = $this->imageFile($owner, $fileId);
		$this->verifyImage($file);
		$entry = compact('messageId', 'targetId', 'fileId', 'x', 'y', 'scale', 'rotation', 'author', 'etag');
		$scope = $this->scope($room, $targetId);
		$current = $this->documents->read($scope);
		$vacant = null;
		if (!isset($current[$messageId]) && count($current) >= self::MAX_PER_TARGET) {
			// Losing the reader's access to a share does not remove another member's sticker.
			foreach ($current as $placement) {
				try {
					$this->talk->visibleMessage($room, $placement['messageId'], $auth);
				} catch (AccessException $e) {
					if ($e->deletedMessage) {
						$vacant = $placement['messageId'];
						break;
					}
					if ($e->reason !== AccessException::NOT_FOUND) {
						throw $e;
					}
				}
			}
		}
		$this->documents->change($scope, null, null, [], static function ($placements) use ($entry, $messageId, $owner, $vacant) {
			if ($vacant !== null) {
				unset($placements[$vacant]);
			}
			$existing = $placements[$messageId] ?? null;
			if ($existing !== null && $existing['author'] !== $owner) {
				throw new RoomToolException(403);
			}
			if ($existing === null && count($placements) >= self::MAX_PER_TARGET) {
				throw new RoomToolException(422);
			}
			$placements[$messageId] = $entry;
			return $placements;
		});
		return $this->expose($entry, $filePath, true);
	}

	public function remove(string $owner, string $room, mixed $messageId, mixed $targetId): object {
		[$messageId, $targetId] = $this->placementIds($messageId, $targetId);
		$scope = $this->scope($room, $targetId);
		if (!isset($this->documents->read($scope)[$messageId])) {
			return new \stdClass();
		}
		$this->documents->change($scope, null, null, [], static function ($placements) use ($messageId, $owner) {
			$entry = $placements[$messageId] ?? null;
			if ($entry !== null && $entry['author'] !== $owner) {
				throw new RoomToolException(403);
			}
			unset($placements[$messageId]);
			return $placements;
		});
		return new \stdClass();
	}

	/** @return list<int> */
	private function targets(mixed $targetIds): array {
		if ($targetIds === '') {
			return [];
		}
		if (!is_string($targetIds) || strlen($targetIds) > 20 * self::MAX_TARGETS) {
			throw new RoomToolException(400);
		}
		$values = explode(',', $targetIds, self::MAX_TARGETS + 1);
		if (count($values) > self::MAX_TARGETS) {
			throw new RoomToolException(400);
		}
		$ids = [];
		foreach ($values as $value) {
			$id = $this->positiveId($value);
			$ids[$id] = $id;
		}
		return array_values($ids);
	}

	/** @return array{int, int} */
	private function placementIds(mixed $messageId, mixed $targetId): array {
		$messageId = $this->positiveId($messageId);
		$targetId = $this->positiveId($targetId);
		if ($messageId === $targetId) {
			throw new RoomToolException(400);
		}
		return [$messageId, $targetId];
	}

	private function positiveId(mixed $value): int {
		$id = (is_int($value) || is_string($value))
			? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
			: false;
		if ($id === false || (string)$id !== (string)$value) {
			throw new RoomToolException(400);
		}
		return $id;
	}

	private function number(mixed $value, float $min, float $max): float {
		if (!(is_int($value) || is_float($value)) || !is_finite($value) || $value < $min || $value > $max) {
			throw new RoomToolException(400);
		}
		return $value;
	}

	private function scope(string $room, int $targetId): string {
		return RoomDocuments::key('stickers', $room, (string)$targetId);
	}

	private function expose(array $placement, string $filePath, bool $canEdit): array {
		unset($placement['author'], $placement['etag']);
		return $placement + ['filePath' => $filePath, 'canEdit' => $canEdit];
	}

	/** @return array{string, int} */
	private function imageReply(string $room, string $auth, int $messageId, int $targetId): array {
		$message = $this->talk->visibleMessage($room, $messageId, $auth);
		$author = $message['actorId'] ?? null;
		$parent = $message['parent'] ?? null;
		if (($message['actorType'] ?? null) !== 'users' || !is_string($author) || $author === ''
			|| !is_array($parent) || ($parent['id'] ?? null) !== $targetId
			|| ($parent['token'] ?? $room) !== $room) {
			throw new RoomToolException(404);
		}
		$params = $message['messageParameters'] ?? null;
		if (!is_array($params)) {
			throw new RoomToolException(404);
		}
		$files = array_values(array_filter($params, static fn ($param) => is_array($param) && ($param['type'] ?? null) === 'file'));
		if (count($files) !== 1) {
			throw new RoomToolException(404);
		}
		$value = $files[0]['id'] ?? null;
		$id = (is_int($value) || is_string($value))
			? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
			: false;
		if ($id === false) {
			throw new RoomToolException(404);
		}
		return [$author, $id];
	}

	/** @return array{File, string, string} */
	private function imageFile(string $owner, int $id): array {
		try {
			$file = $this->files->forUser($owner, $id);
			if ($file instanceof File && $file->isReadable() && $file->getMimetype() === 'image/png') {
				$etag = $file->getEtag();
				$path = $this->files->relativePathForUser($owner, $file);
				if (is_string($etag) && $etag !== '' && $path !== null) {
					return [$file, $path, $etag];
				}
			}
		} catch (NotFoundException|NotPermittedException) {
			// A withdrawn share and a missing file have the same visibility.
		}
		throw new RoomToolException(404);
	}

	private function verifyImage(File $file): void {
		if (!function_exists('imagecreatefromstring')) {
			throw new RoomToolException(503);
		}
		try {
			if ($file->getSize() > self::MAX_BYTES) {
				throw new RoomToolException(422);
			}
			$stream = $file->fopen('r');
			if (!is_resource($stream)) {
				throw new RoomToolException(404);
			}
			try {
				$bytes = stream_get_contents($stream, self::MAX_BYTES + 1);
			} finally {
				fclose($stream);
			}
		} catch (NotFoundException|NotPermittedException) {
			throw new RoomToolException(404);
		}
		if (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
			throw new RoomToolException(422);
		}
		$info = @getimagesizefromstring($bytes);
		if ($info === false || $info['mime'] !== $file->getMimetype() || $info[0] < 1 || $info[1] < 1
			|| $info[0] > self::MAX_EDGE || $info[1] > self::MAX_EDGE || @imagecreatefromstring($bytes) === false) {
			throw new RoomToolException(422);
		}
	}
}
