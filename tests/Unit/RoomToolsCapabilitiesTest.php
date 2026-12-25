<?php

declare(strict_types=1);

namespace OCA\OwnTalkExtensions\Tests\Unit;

use OCA\OwnTalkExtensions\Capabilities;
use OCA\OwnTalkExtensions\Service\ChangeSignal;
use OCA\OwnTalkExtensions\Service\FieldRegistry;
use OCA\OwnTalkExtensions\Service\RoomAccess;
use OCA\OwnTalkExtensions\Service\TalkOcsClient;
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

final class RoomToolsCapabilitiesTest extends TestCase {
	public function testNotifyPushIsListedOnlyWhenItCanDeliver(): void {
		$users = $this->createStub(IUserSession::class);
		$users->method('getUser')->willReturn($this->createStub(IUser::class));
		$rooms = $this->createStub(RoomAccess::class);
		$rooms->method('isTalkAvailable')->willReturn(true);
		$talk = $this->createStub(TalkOcsClient::class);
		$talk->method('origin')->willReturn('https://cloud.example');
		foreach ([true, false] as $available) {
			$signal = $this->createStub(ChangeSignal::class);
			$signal->method('isAvailable')->willReturn($available);
			$cap = new Capabilities($this->createStub(IAppManager::class), $users, $rooms, $this->createStub(FieldRegistry::class),
				$talk, $signal);
			self::assertSame($available, in_array('signal.notifyPush', $cap->getCapabilities()['owntalk_extensions']['features'], true));
		}
	}

	public function testVersionAndFlagsAdvertiseRoomToolsOnlyWithTalkRoleLookup(): void {
		$info = simplexml_load_file(dirname(__DIR__, 2) . '/appinfo/info.xml');
		$version = (string)$info->version;
		self::assertTrue(version_compare($version, '0.7.0', '>='));
		self::assertTrue(version_compare($version, '0.8.0', '>='));
		$appManager = $this->createStub(IAppManager::class);
		$appManager->method('getAppVersion')->willReturn($version);
		$users = $this->createStub(IUserSession::class);
		$users->method('getUser')->willReturn($this->createStub(IUser::class));
		$rooms = $this->createStub(RoomAccess::class);
		$rooms->method('isTalkAvailable')->willReturn(true);
		foreach ([null, 'https://cloud.example'] as $origin) {
			$talk = $this->createStub(TalkOcsClient::class);
			$talk->method('origin')->willReturn($origin);
			$cap = new Capabilities($appManager, $users, $rooms, $this->createStub(FieldRegistry::class), $talk,
				$this->createStub(ChangeSignal::class));
			$data = $cap->getCapabilities()['owntalk_extensions'];
			self::assertSame($version, $data['version']);
			self::assertContains('personal.gifFavorites', $data['features']);
			self::assertSame(function_exists('imagecreatefromstring'), in_array('user.stickerLibrary', $data['features'], true));
			self::assertSame($origin !== null && function_exists('imagecreatefromstring'),
				in_array('chat.stickerPlacements', $data['features'], true));
			self::assertSame($origin !== null && function_exists('imagecreatefromstring'),
				in_array('chat.stickerLayers', $data['features'], true));
			foreach (['chat.checklists', 'chat.unansweredReminders', 'personal.draftHandoff', 'chat.photoNotes',
				'chat.photoNotesSummary'] as $feature) {
				self::assertSame($origin !== null, in_array($feature, $data['features'], true));
			}
		}
	}
}
