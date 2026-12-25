<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Service;

use OCA\OwnTalkExtensions\Db\RoomDocuments;
use OCA\OwnTalkExtensions\Exception\AccessException;
use Psr\Log\LoggerInterface;

/**
 * Tells the conversation about a new pin or reply with an ordinary Talk message from its
 * author that quotes the photo. Every Talk client shows it; OwnTalk recognizes the
 * reference ID and draws it as one line that opens the pin.
 *
 * The room signal and the Talk message are independent. Both follow a committed post. The
 * message goes first: a Redis server that hangs would hold it back for a minute.
 */
final class PhotoNoteMessages {
	public const REFERENCE = 'owntalk-pin-';
	/** Posts this close together extend the previous message instead of adding one. */
	private const MERGE_SECONDS = 120;
	private const MAX_EXCERPT = 280;
	private const MAX_TEXT = 1500;

	public function __construct(private RoomDocuments $documents, private TalkOcsClient $talk,
		private ChangeSignal $signal, private LoggerInterface $logger) {
	}

	public function announce(RoomAccessContext $room, string $authorization, string $author, int $messageId,
		string $scope, string $pinId, int $number, bool $isReply, string $body): void {
		try {
			$line = ($isReply ? '💬 ' : '📍 ') . $number . ': ' . self::excerpt($body);
			$this->announceInTalk($room->token, $authorization, $author, $messageId, $scope, $pinId, $line);
		} catch (\Throwable $e) {
			// The trace would carry the caller's Authorization header.
			$this->logger->warning('Photo note announcement failed: ' . $e::class, ['app' => 'owntalk_extensions']);
		}
		$this->signal->sendPhotoNotes($room->token, $authorization, $room->lobbyActive);
	}

	private function announceInTalk(string $token, string $authorization, string $author, int $messageId,
		string $scope, string $pinId, string $line): void {
		$key = RoomDocuments::key('photoNoteMessage', $scope, $author);
		$last = $this->take($key, $author);
		$told = isset($last['id'], $last['text'], $last['shown'], $last['at']) && time() - $last['at'] <= self::MERGE_SECONDS
			? $this->join($token, $authorization, $last, $line)
			: null;
		if ($told === null) {
			$message = $this->talk->postMessage($token, $authorization, $line, $messageId, self::REFERENCE . $pinId);
			if (!isset($message['id'], $message['message'])) {
				return;
			}
			$told = ['id' => $message['id'], 'text' => $line, 'shown' => $message['message']];
		}
		$this->documents->change($key, $author, null, [], static fn () => $told + ['at' => time()]);
	}

	/** Removes the last message's record, so a second post at the same moment cannot join it too. */
	private function take(string $key, string $author): array {
		$last = [];
		$this->documents->change($key, $author, null, [], static function (array $record) use (&$last) {
			$last = $record;
			return [];
		});
		return $last;
	}

	/**
	 * Adds $line to the author's last message.
	 *
	 * `shown` is the text as Talk returns it, with mentions replaced by placeholders. When it
	 * no longer matches, the author has edited the message and it is left alone.
	 *
	 * @return array{id: int, text: string, shown: string}|null null when the line needs its own message
	 */
	private function join(string $token, string $authorization, array $last, string $line): ?array {
		$id = $last['id'];
		$text = $last['text'] . "\n" . $line;
		if (mb_strlen($text) > self::MAX_TEXT || $this->shownText($token, $authorization, $id) !== $last['shown']) {
			return null;
		}
		try {
			$shown = $this->talk->editMessage($token, $authorization, $id, $text)['message'] ?? null;
		} catch (AccessException) {
			// Talk saves an edit before it calls its signaling server and bots, which can time out.
			$shown = $this->shownText($token, $authorization, $id);
			if ($shown === $last['shown']) {
				return null;
			}
		}
		return $shown === null ? null : compact('id', 'text', 'shown');
	}

	private function shownText(string $token, string $authorization, int $id): ?string {
		try {
			return $this->talk->contextMessage($token, $id, $authorization)['message'] ?? null;
		} catch (AccessException $e) {
			if ($e->reason !== AccessException::NOT_FOUND) {
				throw $e;
			}
			return null;
		}
	}

	private static function excerpt(string $body): string {
		$line = trim((string)preg_replace('/\s+/u', ' ', $body));
		return mb_strlen($line) > self::MAX_EXCERPT ? rtrim(mb_substr($line, 0, self::MAX_EXCERPT)) . '…' : $line;
	}
}
