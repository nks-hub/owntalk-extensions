<?php

declare(strict_types=1);

namespace OCA\OwnTalkExtensions\Tests\Unit;

use OCA\OwnTalkExtensions\Controller\RoomDocumentController;
use OCA\OwnTalkExtensions\Db\RoomDocuments;
use OCA\OwnTalkExtensions\Db\StickerPayloads;
use OCA\OwnTalkExtensions\Exception\AccessException;
use OCA\OwnTalkExtensions\Service\AccessPolicy;
use OCA\OwnTalkExtensions\Service\ChangeSignal;
use OCA\OwnTalkExtensions\Service\PersonalRoomDocuments;
use OCA\OwnTalkExtensions\Service\PhotoFileAccess;
use OCA\OwnTalkExtensions\Service\PhotoNoteMessages;
use OCA\OwnTalkExtensions\Service\PhotoNotes;
use OCA\OwnTalkExtensions\Service\RoomAccess;
use OCA\OwnTalkExtensions\Service\RoomAccessContext;
use OCA\OwnTalkExtensions\Service\StickerLayers;
use OCA\OwnTalkExtensions\Service\StickerPlacements;
use OCA\OwnTalkExtensions\Service\TalkOcsClient;
use OCP\Files\File;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class StickerPlacementsTest extends TestCase {
	private RoomDocumentController $api;
	private array $documents = [];
	private array $messages;
	private array $contextRequests = [];
	private string $userId = 'sender';
	private bool $member = true;
	private bool $roleVerified = true;
	private bool $canChat = true;
	private bool $federated = false;
	private bool $fileReadable = true;
	private string $mime = 'image/png';
	private string $etag = 'version1';
	private string $bytes;

	protected function setUp(): void {
		$png = imagecreatetruecolor(2, 2);
		ob_start();
		imagepng($png);
		$this->bytes = ob_get_clean();

		$this->messages = ['room-a' => [
			10 => ['id' => 10, 'token' => 'room-a'],
			11 => ['id' => 11, 'token' => 'room-a'],
			20 => [
				'id' => 20,
				'token' => 'room-a',
				'actorType' => 'users',
				'actorId' => 'sender',
				'parent' => ['id' => 10, 'token' => 'room-a'],
				'messageParameters' => ['file' => ['type' => 'file', 'id' => '42']],
			],
		]];

		$docs = $this->createStub(RoomDocuments::class);
		$docs->method('read')->willReturnCallback(fn ($key) => $this->documents[$key] ?? []);
		$docs->method('change')->willReturnCallback(function ($key, $owner, $operation, $input, $apply) {
			return $this->documents[$key] = $apply($this->documents[$key] ?? []);
		});

		$talk = $this->createStub(TalkOcsClient::class);
		$talk->method('visibleMessage')->willReturnCallback(function ($room, $id, $auth) {
			self::assertSame('Bearer fixture', $auth);
			$this->contextRequests[] = [$room, $id];
			$message = $this->messages[$room][$id] ?? throw new AccessException(AccessException::NOT_FOUND);
			if (!empty($message['deleted'])) {
				throw new AccessException(AccessException::NOT_FOUND, deletedMessage: true);
			}
			return $message;
		});

		$file = $this->createStub(File::class);
		$file->method('isReadable')->willReturnCallback(fn () => $this->fileReadable);
		$file->method('getMimetype')->willReturnCallback(fn () => $this->mime);
		$file->method('getEtag')->willReturnCallback(fn () => $this->etag);
		$file->method('getSize')->willReturnCallback(fn () => strlen($this->bytes));
		$file->method('fopen')->willReturnCallback(function () {
			$stream = fopen('php://temp', 'w+');
			fwrite($stream, $this->bytes);
			rewind($stream);
			return $stream;
		});
		$files = $this->createStub(PhotoFileAccess::class);
		$files->method('forUser')->willReturnCallback(fn ($uid, $id) => $uid === $this->userId && $id === 42 ? $file : null);
		$files->method('relativePathForUser')->willReturnCallback(fn ($uid) =>
			$uid === 'sender' ? 'Originals/sticker.png' : 'Talk/sticker.png');

		$request = $this->createStub(IRequest::class);
		$request->method('getHeader')->willReturn('Bearer fixture');
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturnCallback(fn () => $this->userId);
		$users = $this->createStub(IUserSession::class);
		$users->method('getUser')->willReturn($user);
		$rooms = $this->createStub(RoomAccess::class);
		$rooms->method('resolve')->willReturnCallback(function ($user, $room, $auth, $fresh) {
			self::assertTrue($fresh);
			if (!$this->member) {
				throw new AccessException(AccessException::NOT_FOUND);
			}
			$role = $this->roleVerified ? RoomAccessContext::ROLE_SOURCE_TALK_OCS : RoomAccessContext::ROLE_SOURCE_NONE;
			return new RoomAccessContext($room, true, $role, 2, 3, $this->canChat ? 128 : 0, federated: $this->federated);
		});
		$this->api = new RoomDocumentController($request, $users, $rooms, $talk, new AccessPolicy(),
			new PersonalRoomDocuments($docs), new PhotoNotes($docs, $files),
			new PhotoNoteMessages($docs, $talk, $this->createStub(ChangeSignal::class), new NullLogger()),
			new StickerPlacements($docs, $talk, $files),
			new StickerLayers($docs, $this->createStub(StickerPayloads::class), $talk));
	}

	private function put(int $messageId = 20, int $targetId = 10, mixed $x = 0.4): \OCP\AppFramework\Http\DataResponse {
		return $this->api->placeSticker('room-a', (string)$messageId, $targetId, $x, 0.6, 0.3, -20);
	}

	public function testMembersSeeOnePlacementAndOnlyTheAuthorCanMoveOrDeleteIt(): void {
		$created = $this->put();
		self::assertSame(200, $created->getStatus());
		self::assertSame([
			'messageId' => 20, 'targetId' => 10, 'fileId' => 42, 'x' => 0.4, 'y' => 0.6,
			'scale' => 0.3, 'rotation' => -20.0, 'filePath' => 'Originals/sticker.png', 'canEdit' => true,
		], $created->getData());
		self::assertArrayNotHasKey('filePath', $this->documents[RoomDocuments::key('stickers', 'room-a', '10')][20]);
		self::assertSame(0.7, $this->put(x: 0.7)->getData()['x']);
		self::assertSame(0.7, $this->put(x: 0.7)->getData()['x']);

		$this->userId = 'reader';
		$list = $this->api->stickerPlacements('room-a', '10,11,10')->getData()['items'];
		self::assertCount(1, $list);
		self::assertSame(0.7, $list[0]['x']);
		self::assertSame('Talk/sticker.png', $list[0]['filePath']);
		self::assertFalse($list[0]['canEdit']);
		self::assertSame(403, $this->put()->getStatus());
		self::assertSame(403, $this->api->deleteSticker('room-a', 20, 10)->getStatus());
		self::assertSame([], $this->api->stickerPlacements('room-b', '10')->getData()['items']);

		$this->userId = 'sender';
		self::assertSame('{}', json_encode($this->api->deleteSticker('room-a', 20, '10')->getData()));
		self::assertSame(200, $this->api->deleteSticker('room-a', 20, 10)->getStatus());
		self::assertSame([], $this->api->stickerPlacements('room-a', '10')->getData()['items']);
	}

	public function testMembershipRoleAndCurrentChatPermissionsApplyToEveryRequest(): void {
		self::assertSame(200, $this->put()->getStatus());
		$this->canChat = false;
		self::assertFalse($this->api->stickerPlacements('room-a', '10')->getData()['items'][0]['canEdit']);
		self::assertSame(403, $this->put()->getStatus());
		self::assertSame(403, $this->api->deleteSticker('room-a', 20, 10)->getStatus());

		$this->roleVerified = false;
		self::assertSame(403, $this->api->stickerPlacements('room-a', '10')->getStatus());
		$this->roleVerified = true;
		$this->federated = true;
		self::assertSame(403, $this->api->stickerPlacements('room-a', '10')->getStatus());

		$this->member = false;
		self::assertSame(404, $this->api->stickerPlacements('room-a', '10')->getStatus());
		self::assertSame(404, $this->put()->getStatus());
		self::assertSame(404, $this->api->deleteSticker('room-a', 20, 10)->getStatus());
	}

	public function testDirectLayersCheckFreshChatPermissionsAndTargetVisibilityForEveryRequest(): void {
		$id = 'c75a772b-db99-4542-86aa-1d504222f46d';
		$place = fn () => $this->api->putStickerLayer('room-a', '10', $id, hash('sha256', $this->bytes),
			base64_encode($this->bytes), 0.2, 0.4, 0.5, 30);
		$move = fn () => $this->api->moveStickerLayer('room-a', '10', $id, 0.4, 0.4, 0.5, 30);
		$erase = fn () => $this->api->deleteStickerLayer('room-a', '10', $id);
		$list = fn () => $this->api->stickerLayers('room-a', '10');
		$image = fn () => $this->api->stickerLayerImage('room-a', '10', $id);
		self::assertSame(200, $place()->getStatus());
		self::assertSame([['room-a', 10]], $this->contextRequests);
		$this->canChat = false;
		self::assertFalse($list()->getData()['items'][0]['canEdit']);
		self::assertSame(200, $image()->getStatus());
		foreach ([$place, $move, $erase] as $action) {
			self::assertSame(403, $action()->getStatus());
		}
		$this->canChat = true;
		$this->userId = 'reader';
		self::assertFalse($list()->getData()['items'][0]['canEdit']);
		self::assertSame(403, $move()->getStatus());
		self::assertSame(403, $erase()->getStatus());
		$this->userId = 'sender';
		$this->messages['room-a'][10]['deleted'] = true;
		self::assertSame([], $list()->getData()['items']);
		foreach ([$image, $place, $move, $erase] as $action) {
			self::assertSame(404, $action()->getStatus());
		}
		$this->federated = true;
		foreach ([$list, $image, $place, $move, $erase] as $action) {
			self::assertSame(403, $action()->getStatus());
		}
		$this->member = false;
		foreach ([$list, $image, $place, $move, $erase] as $action) {
			self::assertSame(404, $action()->getStatus());
		}
	}

	public function testUnrelatedRepliesAmbiguousFilesAndMislabelledImagesCannotBePlaced(): void {
		self::assertSame(404, $this->put(targetId: 11)->getStatus());
		self::assertSame(404, $this->put(targetId: 12)->getStatus());
		self::assertSame(400, $this->put(targetId: 20)->getStatus());

		$params = &$this->messages['room-a'][20]['messageParameters'];
		$params['another'] = ['type' => 'file', 'id' => '42'];
		self::assertSame(404, $this->put()->getStatus());
		unset($params['another']);

		$this->mime = 'text/plain';
		self::assertSame(404, $this->put()->getStatus());
		$this->mime = 'image/png';
		$this->bytes = 'A file named picture.png with text instead of image data';
		self::assertSame(422, $this->put()->getStatus());
		self::assertSame([], $this->documents);
	}

	public function testOnlyPngFilesThatClientsCanDisplayAreAccepted(): void {
		$this->mime = 'image/jpeg';
		self::assertSame(404, $this->put()->getStatus());
		$this->mime = 'image/png';
		$wide = imagecreatetruecolor(1025, 1);
		ob_start();
		imagepng($wide);
		$this->bytes = ob_get_clean();
		self::assertSame(422, $this->put()->getStatus());
		$this->bytes = str_repeat('a', 2097153);
		self::assertSame(422, $this->put()->getStatus());
	}

	public function testDeletedMessagesAndWithdrawnOrChangedFilesRemoveTheOverlayFromReads(): void {
		self::assertSame(200, $this->put()->getStatus());

		$this->fileReadable = false;
		self::assertSame([], $this->api->stickerPlacements('room-a', '10')->getData()['items']);
		$this->fileReadable = true;
		$this->etag = 'version2';
		self::assertSame([], $this->api->stickerPlacements('room-a', '10')->getData()['items']);
		$this->etag = 'version1';

		$target = $this->messages['room-a'][10];
		unset($this->messages['room-a'][10]);
		self::assertSame([], $this->api->stickerPlacements('room-a', '10')->getData()['items']);
		$this->messages['room-a'][10] = $target;
		unset($this->messages['room-a'][20]);
		self::assertSame([], $this->api->stickerPlacements('room-a', '10')->getData()['items']);

		$this->userId = 'reader';
		self::assertSame(403, $this->api->deleteSticker('room-a', 20, 10)->getStatus());
		$this->userId = 'sender';
		self::assertSame(200, $this->api->deleteSticker('room-a', 20, 10)->getStatus());
	}

	public function testRequestsValidateGeometryAndKeepContextLookupsBounded(): void {
		self::assertSame([], $this->api->stickerPlacements('room-a', implode(',', range(1, 25)))->getData()['items']);
		self::assertSame([], $this->contextRequests);
		self::assertSame(400, $this->api->stickerPlacements('room-a', implode(',', range(1, 26)))->getStatus());
		self::assertSame(400, $this->api->stickerPlacements('room-a', '10,-1')->getStatus());
		self::assertSame(400, $this->api->stickerPlacements('room-a', ['10'])->getStatus());
		foreach ([-0.001, 1.01, INF, NAN, '0.4', true] as $x) {
			self::assertSame(400, $this->put(x: $x)->getStatus());
		}
		self::assertSame(400, $this->api->placeSticker('room-a', str_repeat('9', 60), 10, 0, 0, 0.3, 0)->getStatus());
		self::assertSame(400, $this->api->placeSticker('room-a', 20, 10, 0, 0, 0.04, 0)->getStatus());
		self::assertSame(400, $this->api->placeSticker('room-a', 20, 10, 0, 0, 0.3, 181)->getStatus());

		$source = $this->messages['room-a'][20];
		for ($id = 20; $id < 20 + StickerPlacements::MAX_PER_TARGET; ++$id) {
			$this->messages['room-a'][$id] = ['id' => $id] + $source;
			self::assertSame(200, $this->put($id)->getStatus());
		}
		$this->messages['room-a'][50] = ['id' => 50] + $source;
		self::assertSame(422, $this->put(50)->getStatus());
		self::assertSame(200, $this->put(20, 10, 0.8)->getStatus());
		self::assertCount(StickerPlacements::MAX_PER_TARGET, $this->api->stickerPlacements('room-a', '10')->getData()['items']);
		unset($this->messages['room-a'][21]);
		self::assertSame(422, $this->put(50)->getStatus());
		$this->messages['room-a'][22]['deleted'] = true;
		self::assertSame(200, $this->put(50)->getStatus());
		$stored = reset($this->documents);
		self::assertArrayHasKey(21, $stored);
		self::assertArrayNotHasKey(22, $stored);
		self::assertArrayHasKey(50, $stored);
	}
}
