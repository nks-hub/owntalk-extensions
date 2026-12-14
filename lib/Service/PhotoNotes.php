<?php

declare(strict_types=1);

namespace OCA\OwnTalkExtensions\Service;

use OCA\OwnTalkExtensions\Db\RoomDocuments;
use OCA\OwnTalkExtensions\Exception\AccessException;
use OCA\OwnTalkExtensions\Exception\RoomToolException;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;

final class PhotoNotes {
	private const MAX_PHOTOS = 25;

	public function __construct(private RoomDocuments $documents, private PhotoFileAccess $files) {
	}

	public static function scope(string $token, int $messageId, int $fileId, string $version): string {
		return RoomDocuments::key('photo', $token, (string)$messageId, (string)$fileId, $version);
	}

	public function version(string $owner, array $message, int $fileId, ?string $expected): string {
		if (!self::links($message, $fileId)) {
			throw new RoomToolException(404);
		}
		$etag = $this->fileVersion($owner, $fileId);
		if ($etag === '' || ($expected !== null && self::unquote($expected) !== $etag)) {
			throw new RoomToolException(409);
		}
		return $etag;
	}

	private static function links(array $message, int $fileId): bool {
		foreach (($message['messageParameters'] ?? []) as $param) {
			if (is_array($param) && ($param['type'] ?? '') === 'file' && (string)($param['id'] ?? '') === (string)$fileId) {
				return $fileId > 0;
			}
		}
		return false;
	}

	private function fileVersion(string $owner, int $fileId): string {
		try {
			$file = $this->files->forUser($owner, $fileId);
			if (!$file instanceof File || !$file->isReadable() || !str_starts_with($file->getMimetype(), 'image/')) {
				throw new RoomToolException(404);
			}
			return self::unquote((string)$file->getEtag());
		} catch (NotFoundException|NotPermittedException) {
			throw new RoomToolException(404);
		}
	}

	private static function unquote(string $etag): string {
		return strlen($etag) >= 2 && $etag[0] === '"' && str_ends_with($etag, '"') ? substr($etag, 1, -1) : $etag;
	}

	public function notes(string $scope): array {
		return array_values($this->documents->read($scope));
	}

	/**
	 * Counts and the newest post of every listed photo that has a discussion.
	 *
	 * @param mixed $photos `messageId:fileId` pairs separated by commas
	 * @param callable(int): array $message reads a Talk message as the caller
	 */
	public function summary(string $owner, string $token, mixed $photos, callable $message): array {
		if (!is_string($photos) || !preg_match('/^[1-9][0-9]{0,17}:[1-9][0-9]{0,17}(,[1-9][0-9]{0,17}:[1-9][0-9]{0,17})*$/D', $photos)) {
			throw new RoomToolException(400);
		}
		$pairs = array_unique(explode(',', $photos));
		if (count($pairs) > self::MAX_PHOTOS) {
			throw new RoomToolException(400);
		}
		$items = [];
		foreach ($pairs as $pair) {
			[$messageId, $fileId] = array_map('intval', explode(':', $pair));
			try {
				$version = $this->fileVersion($owner, $fileId);
				$notes = $this->documents->read(self::scope($token, $messageId, $fileId, $version));
				if ($notes === [] || !self::links($message($messageId), $fileId)) {
					continue;
				}
			} catch (RoomToolException) {
				continue;
			} catch (AccessException $e) {
				if ($e->reason !== AccessException::NOT_FOUND) {
					throw $e;
				}
				continue;
			}
			$items[] = compact('messageId', 'fileId', 'version') + self::count($notes);
		}
		return ['items' => $items];
	}

	private static function count(array $notes): array {
		$replies = 0;
		$last = null;
		foreach ($notes as $pin) {
			$replies += count($pin['replies']);
			foreach ([$pin, ...$pin['replies']] as $entry) {
				if ($last === null || ($entry['createdAt'] ?? 0) >= ($last['createdAt'] ?? 0)) {
					$last = ['pinId' => $pin['id']] + $entry;
				}
			}
		}
		unset($last['x'], $last['y'], $last['replies']);
		return ['pins' => count($notes), 'replies' => $replies, 'last' => $last];
	}

	/**
	 * @return array{notes: array, number: int|null} `number` is the position of the pin
	 *                                               written to, or null for a repeated request
	 */
	public function write(string $scope, string $author, string $id, string $body, ?string $parent, ?float $x, ?float $y): array {
		PersonalRoomDocuments::uuid($id);
		PersonalRoomDocuments::text($body, 2000);
		if ($parent === null) {
			foreach ([$x, $y] as $p) {
				if ($p === null || !is_finite($p) || $p < 0 || $p > 1) {
					throw new RoomToolException(400);
				}
			}
		} else {
			PersonalRoomDocuments::uuid($parent);
		}
		$input = compact('author', 'id', 'body', 'parent', 'x', 'y');
		$number = null;
		$notes = $this->documents->change($scope, null, $id, $input,
			static function ($notes) use ($author, $id, $body, $parent, $x, $y, &$number) {
				$total = count($notes);
				foreach ($notes as $note) {
					$total += count($note['replies']);
				}
				if ($total >= 256) {
					throw new RoomToolException(422);
				}
				$entry = compact('id', 'author', 'body') + ['createdAt' => time()];
				if ($parent !== null) {
					if (!isset($notes[$parent])) {
						throw new RoomToolException(404);
					}
					if (count($notes[$parent]['replies']) >= 100) {
						throw new RoomToolException(422);
					}
					$notes[$parent]['replies'][] = $entry;
				} else {
					if (count($notes) >= 100) {
						throw new RoomToolException(422);
					}
					$notes[$id] = $entry + ['x' => $x, 'y' => $y, 'replies' => []];
				}
				$number = 1 + (int)array_search($parent ?? $id, array_keys($notes), true);
				return $notes;
			});
		return ['notes' => array_values($notes), 'number' => $number];
	}
}
