<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Service;

use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Asks participants to refresh a conversation's settings or photo notes.
 * Clients keep polling in case notify_push is unavailable or delivery fails.
 */
class ChangeSignal {
	public const MESSAGE = 'owntalk_room_settings';
	public const PHOTO_NOTES = 'owntalk_photo_notes';
	private const QUEUE = 'OCA\\NotifyPush\\Queue\\IQueue';

	public function __construct(
		private IAppManager $appManager,
		private ContainerInterface $container,
		private TalkOcsClient $talk,
		private LoggerInterface $logger,
	) {
	}

	public function isAvailable(): bool {
		return $this->appManager->isEnabledForAnyone('notify_push') && interface_exists(self::QUEUE);
	}

	/**
	 * @return int number of users the signal was queued for
	 */
	public function send(string $token, int $revision, string $authorization): int {
		return $this->broadcast($authorization, self::MESSAGE, ['token' => $token, 'revision' => $revision]);
	}

	public function sendPhotoNotes(string $token, string $authorization): int {
		// The same request also posts a Talk message. Bound the extra lookup.
		return $this->broadcast($authorization, self::PHOTO_NOTES, ['token' => $token], lookupTimeout: 1);
	}

	/** @param array{token: string, revision?: int} $body */
	private function broadcast(string $authorization, string $message, array $body, ?int $lookupTimeout = null): int {
		try {
			if (!$this->isAvailable()) {
				return 0;
			}
			$users = $this->talk->participantUserIds($body['token'], $authorization, $lookupTimeout);
			if ($users === null || $users === []) {
				return 0;
			}
			$queue = $this->container->get(self::QUEUE);
			foreach ($users as $user) {
				$queue->push('notify_custom', [
					'user' => $user,
					'message' => $message,
					'body' => $body,
				]);
			}
		} catch (\Throwable $e) {
			$this->logger->info('notify_push signal failed: ' . $e::class, ['app' => 'owntalk_extensions']);
			return 0;
		}
		return \count($users);
	}
}
