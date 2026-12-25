<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Tests\Unit;

use OCA\OwnTalkExtensions\Service\TalkOcsClient;
use OCA\OwnTalkExtensions\Exception\AccessException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICacheFactory;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class TalkOcsClientTest extends TestCase {
	private array $sentOptions = [];
	private string $sentUrl = '';
	private string $sentMethod = '';

	/** @param array<string, array{int, array}> $routes other answers by a part of the URL */
	private function client(string $origin, int $status, array $data, array $routes = [], ?\Throwable $error = null): TalkOcsClient {
		$answer = function (int $status, array $data): IResponse {
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn($status);
			$response->method('getBody')->willReturn(json_encode(['ocs' => ['meta' => [], 'data' => $data]]));
			return $response;
		};
		$default = $answer($status, $data);
		$routes = array_map(static fn ($route) => $answer(...$route), $routes);
		$http = $this->createMock(IClient::class);
		foreach (['get', 'post', 'put'] as $method) {
			$http->method($method)->willReturnCallback(function (string $url, array $options) use ($default, $routes, $error, $method) {
				$this->sentMethod = $method;
				$this->sentUrl = $url;
				$this->sentOptions = $options;
				if ($error !== null) {
					throw $error;
				}
				foreach ($routes as $part => $response) {
					if (str_contains($url, $part)) {
						return $response;
					}
				}
				return $default;
			});
		}
		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($http);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn($origin);
		$cache = $this->createMock(ICacheFactory::class);
		$cache->method('isLocalCacheAvailable')->willReturn(false);
		return new TalkOcsClient($service, $config, $cache, new NullLogger());
	}

	private static function room(string $actorId): array {
		return ['token' => 'abcd1234', 'type' => 2, 'participantType' => 2, 'actorType' => 'users', 'actorId' => $actorId];
	}

	public function testAnswerForTheCallerIsAccepted(): void {
		$result = $this->client('https://cloud.example', 200, self::room('alice'))
			->getRoom('abcd1234', 'Basic YWxpY2U6cHc=', 'alice', true);
		self::assertSame('ok', $result['status']);
		self::assertSame('https://cloud.example/ocs/v2.php/apps/spreed/api/v4/room/abcd1234', $this->sentUrl);
		self::assertSame('', $this->sentOptions['proxy']);
		self::assertFalse($this->sentOptions['allow_redirects']);
	}

	public function testAnswerForAnotherUserIsRejected(): void {
		$result = $this->client('https://cloud.example', 200, self::room('mallory'))
			->getRoom('abcd1234', 'Basic YWxpY2U6cHc=', 'alice', true);
		self::assertSame('unavailable', $result['status']);
	}

	public function testAMessageIsPostedAndEditedAsTheCaller(): void {
		$client = $this->client('https://cloud.example', 201, ['id' => 77, 'parent' => ['message' => 'Hello']]);
		self::assertSame(77, $client->postMessage('abcd1234', 'Basic YWxpY2U6cHc=', 'Hi', 8, 'owntalk-pin-x')['id']);
		self::assertSame(['post', 'https://cloud.example/ocs/v2.php/apps/spreed/api/v1/chat/abcd1234'],
			[$this->sentMethod, $this->sentUrl]);
		self::assertSame(['message' => 'Hi', 'replyTo' => 8, 'referenceId' => 'owntalk-pin-x'], $this->sentOptions['json']);
		self::assertSame('Basic YWxpY2U6cHc=', $this->sentOptions['headers']['Authorization']);
		self::assertSame(['message' => 'Hello'], $client->editMessage('abcd1234', 'Basic YWxpY2U6cHc=', 77, 'Hello'));
		self::assertSame(['put', 'https://cloud.example/ocs/v2.php/apps/spreed/api/v1/chat/abcd1234/77'],
			[$this->sentMethod, $this->sentUrl]);
	}

	public function testARefusedOrUnsafeMessageIsNotReportedAsSent(): void {
		$refused = $this->client('https://cloud.example', 403, ['id' => 77]);
		self::assertNull($refused->postMessage('abcd1234', 'Basic YWxpY2U6cHc=', 'Hi', 8, 'x'));
		self::assertNull($refused->editMessage('abcd1234', 'Basic YWxpY2U6cHc=', 77, 'Hi'));
		$this->sentUrl = '';
		$client = $this->client('https://cloud.example', 201, ['id' => 77]);
		self::assertNull($client->postMessage('../x', 'Basic YWxpY2U6cHc=', 'Hi', 8, 'x'));
		self::assertNull($client->postMessage('abcd1234', "Basic YWxpY2U6cHc=\r\nX: y", 'Hi', 8, 'x'));
		self::assertSame('', $this->sentUrl);
	}

	public function testATimeoutOrServerErrorIsNotTakenForARefusal(): void {
		$timeout = $this->client('https://cloud.example', 200, [], error: new \RuntimeException());
		foreach ([$timeout, $this->client('https://cloud.example', 500, [])] as $client) {
			try {
				$client->editMessage('abcd1234', 'Basic YWxpY2U6cHc=', 77, 'Hi');
				self::fail('Talk may have saved the edit');
			} catch (AccessException $e) {
				self::assertSame(AccessException::TALK_UNAVAILABLE, $e->reason);
			}
		}
	}

	public function testPlainHttpToAnotherHostIsNotUsed(): void {
		$client = $this->client('http://cloud.example', 200, self::room('alice'));
		self::assertNull($client->origin());
		self::assertSame('unavailable', $client->getRoom('abcd1234', 'Basic YWxpY2U6cHc=', 'alice', true)['status']);
		self::assertSame('', $this->sentUrl);
	}

	public function testHeaderWithTrailingNewlineIsNotForwarded(): void {
		$this->client('https://cloud.example', 200, self::room('alice'))
			->getRoom('abcd1234', "Basic YWxpY2U6cHc=\n", 'alice', true);
		self::assertSame('', $this->sentUrl);
	}

	public function testNotFoundMeansNotAMember(): void {
		$result = $this->client('https://cloud.example', 404, [])->getRoom('abcd1234', 'Bearer abc', 'alice', true);
		self::assertSame('not_member', $result['status']);
	}

	public function testParticipantListKeepsUsersOnceAndSkipsGuests(): void {
		$users = $this->client('https://cloud.example', 200, [
			['actorType' => 'users', 'actorId' => 'alice'],
			['actorType' => 'guests', 'actorId' => 'guest-1'],
			['actorType' => 'users', 'actorId' => 'bob'],
			['actorType' => 'users', 'actorId' => '10023'],
			['actorType' => 'users', 'actorId' => 'visitor', 'participantType' => 5],
			['actorType' => 'users', 'actorId' => 'alice'],
			['actorType' => 'federated_users', 'actorId' => 'carol@remote.example'],
		])->participantUserIds('abcd1234', 'Basic YWxpY2U6cHc=');
		self::assertSame(['alice', 'bob', '10023'], $users);
		self::assertSame('https://cloud.example/ocs/v2.php/apps/spreed/api/v4/room/abcd1234/participants', $this->sentUrl);
		self::assertSame('', $this->sentOptions['proxy']);
		self::assertSame(3, $this->sentOptions['timeout']);
	}

	public function testParticipantsWaitingInTheLobbyCanBeLeftOut(): void {
		$client = $this->client('https://cloud.example', 200, [
			['actorType' => 'users', 'actorId' => 'moderator', 'permissions' => 510],
			['actorType' => 'users', 'actorId' => 'waiting', 'permissions' => 502],
		]);
		self::assertSame(['moderator', 'waiting'], $client->participantUserIds('abcd1234', 'Bearer abc'));
		self::assertSame(['moderator'], $client->participantUserIds('abcd1234', 'Bearer abc', true));
	}

	public function testChannelMembersComeFromTheMentionSearchWhenTheListIsForModeratorsOnly(): void {
		$client = $this->client('https://cloud.example', 200, [], [
			'/participants' => [403, []],
			'/v1/chat/abcd1234/mentions?search=' => [200, [
				['source' => 'calls', 'id' => 'all'], ['source' => 'users', 'id' => 'alice'], ['source' => 'users', 'id' => '10023'],
			]],
		]);
		self::assertSame(['alice', '10023'], $client->participantUserIds('abcd1234', 'Bearer abc'));
	}

	public function testAllParticipantsOfALargeConversationAreReturned(): void {
		$rows = array_map(static fn ($i) => ['actorType' => 'users', 'actorId' => 'user' . $i], range(1, 1500));
		self::assertCount(1500, $this->client('https://cloud.example', 200, $rows)->participantUserIds('abcd1234', 'Bearer abc'));
	}

	public function testParticipantListIsNullWhenTalkRefuses(): void {
		self::assertNull($this->client('https://cloud.example', 404, [])->participantUserIds('abcd1234', 'Basic YWxpY2U6cHc='));
	}

	public function testContextOnlyAcceptsTheRequestedVisibleComment(): void {
		$message = ['id' => 16, 'token' => 'room1', 'messageType' => 'comment', 'systemMessage' => '', 'message' => 'Hello'];
		$client = $this->client('https://cloud.example', 200, [['id' => 15] + $message, $message]);
		self::assertSame($message, $client->visibleMessage('room1', 16, 'Bearer abc'));
		self::assertSame('https://cloud.example/ocs/v2.php/apps/spreed/api/v1/chat/room1/16/context?limit=0', $this->sentUrl);
		self::assertFalse($this->sentOptions['allow_redirects']);
		foreach ([[200, [['token' => 'room2'] + $message]], [200, [['id' => 13] + $message]],
			[200, [['messageType' => 'system'] + $message]], [304, []], [403, []]] as [$status, $body]) {
			try {
				$this->client('https://cloud.example', $status, $body)->visibleMessage('room1', 16, 'Bearer abc');
				self::fail('Talk did not return a visible matching message');
			} catch (AccessException $e) {
				self::assertSame(404, $e->httpStatus());
				self::assertFalse($e->deletedMessage);
			}
		}
		try {
			$this->client('https://cloud.example', 200, [['messageType' => 'comment_deleted'] + $message])
				->visibleMessage('room1', 16, 'Bearer abc');
			self::fail('The deleted comment must remain hidden');
		} catch (AccessException $e) {
			self::assertSame(404, $e->httpStatus());
			self::assertTrue($e->deletedMessage);
		}
	}
}
