<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions;

use OCA\OwnTalkExtensions\Service\BackgroundImageService;
use OCA\OwnTalkExtensions\Service\ChangeSignal;
use OCA\OwnTalkExtensions\Service\FieldRegistry;
use OCA\OwnTalkExtensions\Service\RoomAccess;
use OCA\OwnTalkExtensions\Service\TalkOcsClient;
use OCP\App\IAppManager;
use OCP\Capabilities\ICapability;
use OCP\IUserSession;

final class Capabilities implements ICapability {
	public function __construct(
		private IAppManager $appManager,
		private IUserSession $userSession,
		private RoomAccess $roomAccess,
		private FieldRegistry $fields,
		private TalkOcsClient $talk,
		private ChangeSignal $signal,
	) {
	}

	/**
	 * @return array{owntalk_extensions?: array<string, mixed>}
	 */
	public function getCapabilities(): array {
		$user = $this->userSession->getUser();
		if ($user === null || !$this->roomAccess->isTalkAvailable($user)) {
			return [];
		}
		$roles = $this->talk->origin() !== null;
		$features = $this->fields->features();
		$features[] = 'personal.gifFavorites';
		if (function_exists('imagecreatefromstring')) {
			$features[] = 'user.stickerLibrary';
		}
		if ($roles) {
			$features[] = 'chat.checklists';
			$features[] = 'chat.unansweredReminders';
			$features[] = 'personal.draftHandoff';
			$features[] = 'chat.photoNotes';
			$features[] = 'chat.photoNotesSummary';
			if (function_exists('imagecreatefromstring')) {
				$features[] = 'chat.stickerPlacements';
				$features[] = 'chat.stickerLayers';
			}
			if ($this->signal->isAvailable()) {
				$features[] = 'signal.notifyPush';
			}
		}
		return [
			'owntalk_extensions' => [
				'version' => $this->appManager->getAppVersion('owntalk_extensions'),
				'api' => 1,
				'features' => $features,
				'acl' => $roles ? 'roles' : 'membership',
				'roomTypes' => ['one2one', 'group', 'public'],
				'presets' => FieldRegistry::PRESETS,
				'limits' => [
					'maxImageBytes' => BackgroundImageService::MAX_BYTES,
					'maxImageEdge' => BackgroundImageService::MAX_EDGE,
				],
			],
		];
	}
}
