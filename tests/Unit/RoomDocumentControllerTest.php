<?php

declare(strict_types=1);

namespace OCA\OwnTalkExtensions\Tests\Unit;

use OCA\OwnTalkExtensions\Controller\RoomDocumentController;
use OCA\OwnTalkExtensions\Db\RoomDocuments;
use OCA\OwnTalkExtensions\Exception\AccessException;
use OCA\OwnTalkExtensions\Exception\RoomToolException;
use OCA\OwnTalkExtensions\Service\AccessPolicy;
use OCA\OwnTalkExtensions\Service\ChangeSignal;
use OCA\OwnTalkExtensions\Service\PersonalRoomDocuments;
use OCA\OwnTalkExtensions\Service\PhotoNoteMessages;
use OCA\OwnTalkExtensions\Service\PhotoNotes;
use OCA\OwnTalkExtensions\Service\PhotoFileAccess;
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

final class RoomDocumentControllerTest extends TestCase {
	private const A = '10000000-0000-4000-8000-000000000001';
	private const B = '10000000-0000-4000-8000-000000000002';
	private const C = '10000000-0000-4000-8000-000000000003';
	private string $owner = 'alice';
	private bool $member = true;
	private bool $editable = true;
	private bool $readable = true;
	private string $version = '"v1"';
	private array $visible;
	private RoomDocumentController $api;
	/** @var list<array{string, mixed, string}> Talk writes in order: kind, quoted or edited ID, text */
	private array $posted = [];
	private array $signals = [];
	private bool $signalledLobby = false;
	private bool $talkThrows = false;
	private bool $talkTakesMessages = true;
	private bool $talkTakesEdits = true;
	/** An edit Talk answers too late: null for an ordinary answer, else whether it was saved */
	private ?bool $lateEditSaved = null;
	private int $readOnly = 0;
	private bool $lobby = false;

	protected function setUp(): void {
		$state = $ops = [];
		$documents = $this->createStub(RoomDocuments::class);
		$documents->method('read')->willReturnCallback(function ($scope) use (&$state) { return $state[$scope] ?? []; });
		$documents->method('operation')->willReturnCallback(function ($scope, $id) use (&$ops) { return $ops[$scope][$id] ?? null; });
		$documents->method('change')->willReturnCallback(function ($scope, $owner, $id, $input, $apply) use (&$ops, &$state) {
			$hash = hash('sha256', json_encode($input));
			if ($id !== null && isset($ops[$scope][$id])) {
				if ($ops[$scope][$id] !== $hash) {
					throw new RoomToolException(409);
				}
			} else {
				$state[$scope] = $apply($state[$scope] ?? []);
				if ($id !== null) {
					$ops[$scope][$id] = $hash;
				}
			}
			return $state[$scope];
		});
		$request = $this->createStub(IRequest::class);
		$request->method('getHeader')->willReturn('Bearer fixture');
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturnCallback(fn () => $this->owner);
		$users = $this->createStub(IUserSession::class);
		$users->method('getUser')->willReturn($user);
		$rooms = $this->createStub(RoomAccess::class);
		$rooms->method('isTalkAvailable')->willReturn(true);
		$rooms->method('resolve')->willReturnCallback(function ($user, $token) {
			if (!$this->member) {
				throw new AccessException(AccessException::NOT_FOUND);
			}
			return new RoomAccessContext($token, true, RoomAccessContext::ROLE_SOURCE_TALK_OCS, 2,
				$this->readOnly === 1 || $this->lobby ? 2 : 3, $this->editable ? 128 : 0, $this->readOnly, false, $this->lobby);
		});
		$this->visible = [
			7 => ['isThread' => true, 'threadId' => 7],
			8 => ['threadId' => 7, 'messageParameters' => ['file' => ['type' => 'file', 'id' => '12']]],
			9 => ['threadId' => 9],
		];
		$talk = $this->createStub(TalkOcsClient::class);
		$talk->method('contextMessage')->willReturnCallback(fn ($room, $id) =>
			$this->visible[$id] ?? throw new AccessException(AccessException::NOT_FOUND));
		$talk->method('postMessage')->willReturnCallback(function ($room, $auth, $text, $replyTo, $reference) {
			if ($this->talkThrows) {
				throw new \RuntimeException();
			}
			if (!$this->talkTakesMessages) {
				return null;
			}
			$this->posted[] = ['post', $replyTo, $text, $reference];
			$id = 1000 + count($this->posted);
			// Talk returns mentions as placeholders.
			return $this->visible[$id] = ['id' => $id, 'message' => str_replace('@bob', '{mention-user1}', $text)];
		});
		$talk->method('editMessage')->willReturnCallback(function ($room, $auth, $id, $text) {
			if (!$this->talkTakesEdits) {
				return null;
			}
			if ($this->lateEditSaved !== false) {
				$this->posted[] = ['edit', $id, $text];
				$this->visible[$id]['message'] = str_replace('@bob', '{mention-user1}', $text);
			}
			if ($this->lateEditSaved !== null) {
				throw new AccessException(AccessException::TALK_UNAVAILABLE);
			}
			return $this->visible[$id];
		});
		$file = $this->createStub(File::class);
		$file->method('isReadable')->willReturnCallback(fn () => $this->readable);
		$file->method('getMimetype')->willReturn('image/jpeg');
		$file->method('getEtag')->willReturnCallback(fn () => $this->version);
		$files = $this->createStub(PhotoFileAccess::class);
		$files->method('forUser')->willReturnCallback(fn ($owner, $id) => $owner === $this->owner && $id === 12 ? $file : null);
		$signal = $this->createStub(ChangeSignal::class);
		$signal->method('sendPhotoNotes')->willReturnCallback(function ($room, $auth, $lobbyActive) {
			$this->signals[] = [$room, $auth];
			$this->signalledLobby = $lobbyActive;
			return 2;
		});
		$this->api = new RoomDocumentController($request, $users, $rooms, $talk, new AccessPolicy(),
			new PersonalRoomDocuments($documents), new PhotoNotes($documents, $files),
			new PhotoNoteMessages($documents, $talk, $signal, new NullLogger()), new StickerPlacements($documents, $talk, $files),
			$this->createStub(StickerLayers::class));
	}

	public function testFavoriteReplayAfterARemoteRemovalDoesNotRestoreTheGif(): void {
		self::assertTrue($this->api->saveGif('giphy', 'abc123', self::A, 'Hello')->getData()['saved']);
		self::assertSame('Hello', $this->api->gifs()->getData()['items'][0]['title']);
		$this->owner = 'bob';
		self::assertSame([], $this->api->gifs()->getData()['items']);
		self::assertTrue($this->api->saveGif('giphy', 'abc123', self::A)->getData()['saved']);
		$this->owner = 'alice';
		self::assertFalse($this->api->deleteGif('giphy', 'abc123', self::B)->getData()['saved']);
		self::assertFalse($this->api->saveGif('giphy', 'abc123', self::A, 'Hello')->getData()['saved']);
		self::assertSame(409, $this->api->saveGif('giphy', 'different', self::A, 'Hello')->getStatus());
		self::assertSame(400, $this->api->saveGif('unknown', 'abc123', self::C)->getStatus());
	}

	public function testDraftSiblingsSurviveTransferAndOnlyTheSentVersionIsRemoved(): void {
		self::assertSame(404, $this->api->writeDraft('room1', 7, self::A, 'Hi', null, 9)->getStatus());
		self::assertSame(200, $this->api->writeDraft('room1', 7, self::A, 'Hi', null, 8)->getStatus());
		$this->api->writeDraft('room1', 7, self::B, 'Phone', self::A, 8);
		$this->api->writeDraft('room1', 7, self::C, 'Desktop', self::A, 8);
		$this->owner = 'bob';
		self::assertSame([], $this->api->drafts('room1', 7)->getData()['variants']);
		$this->owner = 'alice';
		self::assertSame([], $this->api->drafts('room1', 0)->getData()['variants']);
		self::assertSame([], $this->api->drafts('room2', 7)->getData()['variants']);
		$variants = $this->api->drafts('room1', 7)->getData()['variants'];
		self::assertSame(['Desktop', 'Phone'], array_column($variants, 'text'));
		self::assertSame([8, 8], array_column($variants, 'replyTo'));
		$this->api->deleteDraft('room1', 7, self::B);
		self::assertSame([self::C], array_column($this->api->writeDraft('room1', 7, self::B, 'Phone', self::A, 8)->getData()['variants'], 'id'));
		unset($this->visible[8]);
		self::assertNull($this->api->drafts('room1', 7)->getData()['variants'][0]['replyTo']);
		$this->member = false;
		self::assertSame(404, $this->api->drafts('room1', 7)->getStatus());
	}

	public function testPhotoNotesRequireTheOriginalMessageFileAndVersionForEveryParticipant(): void {
		self::assertSame(404, $this->api->photoNotes('room1', 9, 12)->getStatus());
		self::assertSame(404, $this->api->photoNotes('room1', 8, 13)->getStatus());
		self::assertSame('v1', $this->api->photoNotes('room1', 8, 12)->getData()['version']);
		self::assertSame(400, $this->api->addNote('room1', 8, 12, 'v1', self::A, -0.1, 0, 'Hi')->getStatus());
		self::assertSame(400, $this->api->addNote('room1', 8, 12, 'v1', self::A, 'invalid', 0, 'Hi')->getStatus());
		$add = fn () => $this->api->addNote('room1', 8, 12, 'v1', self::A, 0.2, 0.9, 'Here');
		self::assertSame(200, $add()->getStatus());
		self::assertCount(1, $add()->getData()['notes']);
		self::assertSame([['room1', 'Bearer fixture']], $this->signals);
		$this->owner = 'bob';
		self::assertSame(409, $add()->getStatus());
		$get = fn () => $this->api->photoNotes('room1', 8, 12, 'v1');
		$reply = fn () => $this->api->reply('room1', 8, 12, self::A, '"v1"', self::B, 'Yes');
		self::assertSame('bob', $reply()->getData()['notes'][0]['replies'][0]['author']);
		self::assertCount(1, $reply()->getData()['notes'][0]['replies']);
		$this->editable = false;
		self::assertFalse($get()->getData()['canEdit']);
		self::assertSame(403, $reply()->getStatus());
		$this->version = 'v2';
		self::assertSame(409, $get()->getStatus());
		self::assertSame([], $this->api->photoNotes('room1', 8, 12)->getData()['notes']);
		$this->readable = false;
		self::assertSame(404, $reply()->getStatus());
		$this->member = false;
		self::assertSame(404, $get()->getStatus());
		self::assertSame([['room1', 'Bearer fixture'], ['room1', 'Bearer fixture']], $this->signals);
	}

	public function testANewPinAndItsRepliesAreToldToTheConversationOnce(): void {
		$add = fn () => $this->api->addNote('room1', 8, 12, 'v1', self::A, 0.2, 0.9, "Too\n narrow");
		$add();
		$add();
		self::assertSame([['post', 8, '📍 1: Too narrow', 'owntalk-pin-' . self::A]], $this->posted);

		$this->api->addNote('room1', 8, 12, 'v1', self::B, 0.5, 0.5, 'And here');
		self::assertSame(['edit', 1001, "📍 1: Too narrow\n📍 2: And here"], $this->posted[1]);
		self::assertCount(2, $this->signals);

		$this->owner = 'bob';
		$this->api->reply('room1', 8, 12, self::B, 'v1', self::C, str_repeat('a', 400));
		self::assertSame('post', $this->posted[2][0]);
		self::assertSame('💬 2: ' . str_repeat('a', 280) . '…', $this->posted[2][2]);
		self::assertSame('owntalk-pin-' . self::B, $this->posted[2][3]);
	}

	public function testAPinIsKeptWhenTalkRefusesTheMessageOrTheEdit(): void {
		$this->talkTakesMessages = false;
		self::assertSame(200, $this->api->addNote('room1', 8, 12, 'v1', self::A, 0.2, 0.9, 'One')->getStatus());
		self::assertSame([], $this->posted);
		self::assertCount(1, $this->signals);
		$this->talkTakesMessages = true;
		$this->api->addNote('room1', 8, 12, 'v1', self::B, 0.2, 0.9, 'Two');
		$this->talkTakesEdits = false;
		$this->api->addNote('room1', 8, 12, 'v1', self::C, 0.2, 0.9, 'Three');
		self::assertSame(['📍 2: Two', '📍 3: Three'], array_column($this->posted, 2));
		self::assertCount(3, $this->api->photoNotes('room1', 8, 12)->getData()['notes']);
	}

	public function testAMessageItsAuthorEditedOrDeletedIsLeftAlone(): void {
		$add = fn (string $id, string $body) => $this->api->addNote('room1', 8, 12, 'v1', $id, 0.2, 0.9, $body);
		$add(self::A, 'Door code is 4711');
		$this->visible[1001]['message'] = '(removed)';
		$add(self::B, 'Two');
		self::assertSame(['post', 8, '📍 2: Two', 'owntalk-pin-' . self::B], $this->posted[1]);
		self::assertSame('(removed)', $this->visible[1001]['message']);
		unset($this->visible[1002]);
		$add(self::C, 'Three');
		self::assertSame(['post', 8, '📍 3: Three', 'owntalk-pin-' . self::C], $this->posted[2]);
	}

	public function testPostsWithMentionsAreStillJoined(): void {
		$this->api->addNote('room1', 8, 12, 'v1', self::A, 0.2, 0.9, 'Look @bob');
		$this->api->addNote('room1', 8, 12, 'v1', self::B, 0.2, 0.9, 'Here @bob');
		self::assertSame(['edit', 1001, "📍 1: Look @bob\n📍 2: Here @bob"], $this->posted[1]);
	}

	public function testAnEditWithoutAnAnswerIsPostedAgainOnlyWhenTalkDidNotSaveIt(): void {
		$add = fn (string $id, string $body) => $this->api->addNote('room1', 8, 12, 'v1', $id, 0.2, 0.9, $body);
		$add(self::A, 'One');
		$this->lateEditSaved = true;
		$add(self::B, 'Two');
		self::assertSame(['post', 'edit'], array_column($this->posted, 0));
		$this->lateEditSaved = false;
		$add(self::C, 'Three');
		self::assertSame(['📍 1: One', "📍 1: One\n📍 2: Two", '📍 3: Three'], array_column($this->posted, 2));
	}

	public function testModeratorsCannotPinInAReadOnlyConversation(): void {
		$this->readOnly = 1;
		self::assertFalse($this->api->photoNotes('room1', 8, 12)->getData()['canEdit']);
		self::assertSame(403, $this->api->addNote('room1', 8, 12, 'v1', self::A, 0.2, 0.9, 'Here')->getStatus());
		self::assertSame([], $this->posted);
	}

	public function testTheSignalKnowsThatTheLobbyIsOn(): void {
		$this->lobby = true;
		self::assertSame(200, $this->api->addNote('room1', 8, 12, 'v1', self::A, 0.2, 0.9, 'Here')->getStatus());
		self::assertTrue($this->signalledLobby);
	}

	public function testTalkFailureLeavesTheSavedPostAndItsSignalIntact(): void {
		$this->talkThrows = true;
		$add = fn () => $this->api->addNote('room1', 8, 12, 'v1', self::A, 0.2, 0.9, 'Here');
		self::assertSame(200, $add()->getStatus());
		self::assertCount(1, $this->api->photoNotes('room1', 8, 12)->getData()['notes']);
		self::assertSame(200, $add()->getStatus());
		self::assertSame([['room1', 'Bearer fixture']], $this->signals);
	}

	public function testSummaryCountsOnlyPhotosTheCallerCanStillOpen(): void {
		self::assertSame(400, $this->api->photoNotesSummary('room1')->getStatus());
		self::assertSame(400, $this->api->photoNotesSummary('room1', '8')->getStatus());
		self::assertSame(400, $this->api->photoNotesSummary('room1', '8:12,')->getStatus());
		self::assertSame(400, $this->api->photoNotesSummary('room1',
			implode(',', array_map(static fn ($i) => "$i:12", range(1, 26))))->getStatus());
		self::assertSame([], $this->api->photoNotesSummary('room1', '8:12,9:12')->getData()['items']);

		$this->api->addNote('room1', 8, 12, 'v1', self::A, 0.2, 0.9, 'Here');
		$this->api->addNote('room1', 8, 12, 'v1', self::C, 0.3, 0.9, 'There');
		$this->owner = 'bob';
		$this->api->reply('room1', 8, 12, self::A, 'v1', self::B, 'Yes');
		$items = $this->api->photoNotesSummary('room1', '8:12,8:12,9:12,8:13')->getData()['items'];
		self::assertCount(1, $items);
		self::assertSame([8, 12, 'v1', 2, 1], [$items[0]['messageId'], $items[0]['fileId'], $items[0]['version'],
			$items[0]['pins'], $items[0]['replies']]);
		self::assertSame(['pinId', 'id', 'author', 'body', 'createdAt'], array_keys($items[0]['last']));
		self::assertContains($items[0]['last']['id'], [self::B, self::C]);

		$this->version = 'v2';
		self::assertSame([], $this->api->photoNotesSummary('room1', '8:12')->getData()['items']);
		$this->version = 'v1';
		$visible = $this->visible;
		unset($this->visible[8]);
		self::assertSame([], $this->api->photoNotesSummary('room1', '8:12')->getData()['items']);
		$this->visible = $visible;
		$this->readable = false;
		self::assertSame([], $this->api->photoNotesSummary('room1', '8:12')->getData()['items']);
		$this->readable = true;
		$this->member = false;
		self::assertSame(404, $this->api->photoNotesSummary('room1', '8:12')->getStatus());
	}

	public function testFullPhotoAndThreadStayReadableAndDistinguishLimitsFromAVersionChange(): void {
		$id = static fn (int $i) => sprintf('10000000-0000-4000-8000-%012d', $i);
		$pin = fn (int $i) => $this->api->addNote('room1', 8, 12, 'v1', $id($i), .4, .6, 'Point');
		$reply = fn (int $i, int $parent) => $this->api->reply('room1', 8, 12, $id($parent), 'v1', $id($i), 'Reply');
		for ($i = 1; $i <= 100; ++$i) {
			$pin($i);
		}
		self::assertSame(422, $pin(101)->getStatus());
		for ($i = 101; $i <= 200; ++$i) {
			$reply($i, 1);
		}
		self::assertSame(422, $reply(201, 1)->getStatus());
		for ($i = 201; $i <= 256; ++$i) {
			$reply($i, 2);
		}
		self::assertSame(422, $reply(257, 2)->getStatus());
		self::assertSame(200, $reply(256, 2)->getStatus());
		$notes = $this->api->photoNotes('room1', 8, 12, 'v1')->getData()['notes'];
		self::assertCount(100, $notes);
		self::assertCount(100, $notes[0]['replies']);
		self::assertCount(56, $notes[1]['replies']);
	}
}
