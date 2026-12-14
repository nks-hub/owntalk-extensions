<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Service;

use OCA\OwnTalkExtensions\Db\RoomDocuments;

/**
 * Tells the conversation about a new pin or reply with an ordinary Talk message from its
 * author that quotes the photo. Every Talk client shows it; OwnTalk recognizes the
 * reference ID and draws it as one line that opens the pin.
 *
 * Best effort: the post on the photo is kept even when Talk does not take the message.
 */
final class PhotoNoteMessages {
	public const REFERENCE = 'owntalk-pin-';
	/** Posts this close together extend the previous message instead of adding one. */
	private const MERGE_SECONDS = 120;
	private const MAX_EXCERPT = 280;
	private const MAX_TEXT = 1500;

	public function __construct(private RoomDocuments $documents, private TalkOcsClient $talk) {
	}

	public function announce(string $token, string $authorization, string $author, int $messageId,
		string $scope, string $pinId, int $number, bool $isReply, string $body): void {
		$line = ($isReply ? '💬 ' : '📍 ') . $number . ': ' . self::excerpt($body);
		$key = RoomDocuments::key('photoNoteMessage', $scope, $author);
		$last = $this->documents->read($key);
		if (isset($last['id'], $last['text'], $last['at']) && time() - $last['at'] <= self::MERGE_SECONDS) {
			$text = $last['text'] . "\n" . $line;
			if (mb_strlen($text) <= self::MAX_TEXT && $this->talk->editMessage($token, $authorization, $last['id'], $text)) {
				$this->remember($key, $author, $last['id'], $text);
				return;
			}
		}
		$id = $this->talk->postMessage($token, $authorization, $line, $messageId, self::REFERENCE . $pinId);
		if ($id !== null) {
			$this->remember($key, $author, $id, $line);
		}
	}

	private function remember(string $key, string $author, int $id, string $text): void {
		$this->documents->change($key, $author, null, [], static fn () => ['id' => $id, 'text' => $text, 'at' => time()]);
	}

	private static function excerpt(string $body): string {
		$line = trim((string)preg_replace('/\s+/u', ' ', $body));
		return mb_strlen($line) > self::MAX_EXCERPT ? rtrim(mb_substr($line, 0, self::MAX_EXCERPT)) . '…' : $line;
	}
}
