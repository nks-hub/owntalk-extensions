<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Controller;

use OCA\OwnTalkExtensions\AppInfo\Application;
use OCA\OwnTalkExtensions\Exception\RoomToolException;
use OCA\OwnTalkExtensions\Service\RoomAccess;
use OCA\OwnTalkExtensions\Service\StickerLibrary;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

final class StickerLibraryController extends OCSController {
	public function __construct(IRequest $request, private IUserSession $users, private RoomAccess $rooms,
		private StickerLibrary $stickers) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function personal(callable $operation): DataResponse {
		$user = $this->users->getUser();
		if ($user === null) {
			return new DataResponse([], 401);
		}
		if (!$this->rooms->isTalkAvailable($user)) {
			return new DataResponse([], 403);
		}
		try {
			return new DataResponse($operation($user->getUID()), 200, ['Cache-Control' => 'private, no-store']);
		} catch (RoomToolException $error) {
			return new DataResponse([], $error->status);
		}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/personal/stickers')]
	public function index(): DataResponse {
		return $this->personal(fn ($owner) => $this->stickers->list($owner));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 180, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/personal/stickers/{id}')]
	public function show(string $id): DataResponse {
		return $this->personal(fn ($owner) => $this->stickers->get($owner, $id));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/personal/stickers/{id}')]
	public function save(string $id, string $png, ?string $operationId = null): DataResponse {
		return $this->personal(fn ($owner) => $this->stickers->put($owner, $id, $png, $operationId));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/personal/stickers/{id}')]
	public function remove(string $id, ?string $operationId = null): DataResponse {
		return $this->personal(fn ($owner) => $this->stickers->remove($owner, $id, $operationId));
	}
}
