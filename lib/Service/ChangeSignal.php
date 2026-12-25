<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Service;

use OCP\App\IAppManager;
use OCP\IAppConfig;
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
		private IAppConfig $appConfig,
		private ContainerInterface $container,
		private TalkOcsClient $talk,
		private LoggerInterface $logger,
	) {
	}

	/** `occ notify_push:setup` writes the endpoint; before that no client can connect. */
	public function isAvailable(): bool {
		return $this->appManager->isEnabledForAnyone('notify_push') && interface_exists(self::QUEUE)
			&& $this->appConfig->getValueString('notify_push', 'base_endpoint') !== '';
	}

	/**
	 * @return int number of users the signal was queued for
	 */
	public function send(string $token, int $revision, string $authorization): int {
		return $this->broadcast($authorization, self::MESSAGE, ['token' => $token, 'revision' => $revision]);
	}

	public function sendPhotoNotes(string $token, string $authorization, bool $lobbyActive): int {
		return $this->broadcast($authorization, self::PHOTO_NOTES, ['token' => $token], $lobbyActive);
	}

	/**
	 * @param array{token: string, revision?: int} $body
	 * @param bool $skipLobby leave out users waiting in the lobby
	 */
	private function broadcast(string $authorization, string $message, array $body, bool $skipLobby = false): int {
		try {
			if (!$this->isAvailable()) {
				return 0;
			}
			$users = $this->talk->participantUserIds($body['token'], $authorization, $skipLobby);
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
			$this->logger->warning('notify_push signal failed: ' . $e::class, ['app' => 'owntalk_extensions']);
			return 0;
		}
		return \count($users);
	}
}
