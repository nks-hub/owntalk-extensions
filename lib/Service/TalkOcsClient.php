<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Service;

use OCA\OwnTalkExtensions\Exception\AccessException;
use OCP\Http\Client\IClientService;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Asks this server's public Talk OCS API about a conversation on behalf of the caller.
 *
 * The caller's Authorization header is forwarded only to the origin from the
 * admin-controlled "overwrite.cli.url", never to a host taken from the request,
 * never through the configured outgoing proxy, and never with redirects. The
 * header is not stored or logged; only a hash of it is part of the cache key.
 * The answer is accepted only when Talk reports the same user as the caller.
 */
class TalkOcsClient {
	private const MAX_BODY_BYTES = 262144;
	private const MAX_PARTICIPANTS_BYTES = 2097152;
	private const PARTICIPANT_SELF_JOINED = 5;
	private const PERMISSION_LOBBY_IGNORE = 8;
	private const CACHE_TTL = 15;

	private ?ICache $cache;

	public function __construct(
		private IClientService $clientService,
		private IConfig $config,
		ICacheFactory $cacheFactory,
		private LoggerInterface $logger,
	) {
		$this->cache = $cacheFactory->isLocalCacheAvailable() ? $cacheFactory->createLocal('owntalk_extensions_roles') : null;
	}

	public function origin(): ?string {
		$url = rtrim($this->config->getSystemValueString('overwrite.cli.url', ''), '/');
		$parts = parse_url($url);
		if (!\is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['query'])) {
			return null;
		}
		if ($parts['scheme'] === 'https') {
			return $url;
		}
		// Plain HTTP only to the local machine, where no network sits between the hops.
		if ($parts['scheme'] === 'http' && \in_array($parts['host'], ['localhost', '127.0.0.1', '[::1]'], true)) {
			return $url;
		}
		return null;
	}

	/**
	 * Role data for $userId in $token. With $fresh = false a result up to 15 s old may be
	 * returned; writes must pass $fresh = true.
	 *
	 * @return array{status: 'ok', data: array<string, mixed>}|array{status: 'not_member'}|array{status: 'unavailable'}
	 */
	public function getRoom(string $token, string $authorization, string $userId, bool $fresh): array {
		$origin = $this->origin();
		if ($origin === null || !preg_match('/^(Basic|Bearer) [A-Za-z0-9+\/=._~-]+$/D', $authorization)) {
			return ['status' => 'unavailable'];
		}

		$key = hash('sha256', $userId . "\n" . $token . "\n" . $authorization);
		if (!$fresh && $this->cache !== null) {
			$cached = $this->cache->get($key);
			if (\is_array($cached) && isset($cached['status'])) {
				return $cached;
			}
		}

		$result = $this->fetch($origin, $token, $authorization, $userId);
		if ($this->cache !== null && $result['status'] !== 'unavailable') {
			$this->cache->set($key, $result, self::CACHE_TTL);
		}
		return $result;
	}

	/**
	 * User IDs of the conversation's participants as the caller sees them, or null when
	 * Talk cannot be asked. Used only to address change signals, never for access.
	 *
	 * Users who only followed a public link are left out: this app answers them with 404.
	 *
	 * @param bool $skipLobby leave out users waiting in the lobby
	 * @return list<string>|null
	 */
	public function participantUserIds(string $token, string $authorization, bool $skipLobby = false): ?array {
		$origin = $this->origin();
		if ($origin === null || !preg_match(RoomAccess::TOKEN_PATTERN, $token)
			|| !preg_match('/^(Basic|Bearer) [A-Za-z0-9+\/=._~-]+$/D', $authorization)) {
			return null;
		}
		$api = $origin . '/ocs/v2.php/apps/spreed/api';
		[$status, $list] = $this->fetchList($api . '/v4/room/' . $token . '/participants', $authorization);
		if ($status === 403) {
			// Talk 25 shows the participants of a channel only to its moderators. Members who
			// may write there still get everybody from the mention search.
			[$status, $list] = $this->fetchList($api . '/v1/chat/' . $token . '/mentions?search=', $authorization);
		}
		if ($list === null) {
			$this->logger->warning('Change signal not sent, Talk gave no participant list: HTTP ' . $status, ['app' => 'owntalk_extensions']);
			return null;
		}
		$users = [];
		foreach ($list as $row) {
			$id = $row['actorId'] ?? $row['id'] ?? null;
			if (($row['actorType'] ?? $row['source'] ?? null) !== 'users' || !\is_string($id) || $id === ''
				|| ($row['participantType'] ?? null) === self::PARTICIPANT_SELF_JOINED
				|| ($skipLobby && (($row['permissions'] ?? 0) & self::PERMISSION_LOBBY_IGNORE) === 0)) {
				continue;
			}
			$users[$id] = true;
		}
		// PHP turns numeric array keys into integers, notify_push accepts only strings.
		return array_map('strval', array_keys($users));
	}

	/** @return array{int, list<array<string, mixed>>|null} HTTP status (0 without an answer) and the rows */
	private function fetchList(string $url, string $authorization): array {
		try {
			$response = $this->clientService->newClient()->get($url, $this->options($authorization));
		} catch (\Throwable $e) {
			$this->logger->info('Talk OCS participant lookup failed: ' . $e::class, ['app' => 'owntalk_extensions']);
			return [0, null];
		}
		$status = $response->getStatusCode();
		$body = $response->getBody();
		if ($status !== 200 || !\is_string($body)) {
			return [$status, null];
		}
		if (\strlen($body) > self::MAX_PARTICIPANTS_BYTES) {
			$this->logger->info('Talk OCS participant list is over 2 MiB', ['app' => 'owntalk_extensions']);
			return [$status, null];
		}
		$list = json_decode($body, true, 16)['ocs']['data'] ?? null;
		return [$status, \is_array($list) && array_is_list($list) ? array_filter($list, 'is_array') : null];
	}

	/** Reads only a message Talk exposes to the authenticated participant. */
	public function visibleMessage(string $token, int $id, string $authorization): array {
		$message = $this->contextMessage($token, $id, $authorization);
		if (($message['messageType'] ?? null) !== 'comment' || !empty($message['systemMessage'])) {
			throw new AccessException(AccessException::NOT_FOUND);
		}
		return $message;
	}

	public function contextMessage(string $token, int $id, string $authorization): array {
		$origin = $this->origin();
		if ($origin === null || !preg_match(RoomAccess::TOKEN_PATTERN, $token) || $id < 1
			|| !preg_match('/^(Basic|Bearer) [A-Za-z0-9+\/=._~-]+$/D', $authorization)) {
			throw new AccessException(AccessException::NOT_FOUND);
		}
		try {
			$response = $this->clientService->newClient()->get(
				$origin . '/ocs/v2.php/apps/spreed/api/v1/chat/' . $token . '/' . $id . '/context?limit=0',
				$this->options($authorization));
			$status = $response->getStatusCode();
			if (in_array($status, [304, 401, 403, 404, 412], true)) {
				throw new AccessException(AccessException::NOT_FOUND);
			}
			$body = $response->getBody();
			if ($status !== 200 || !is_string($body) || strlen($body) > self::MAX_PARTICIPANTS_BYTES) {
				throw new \UnexpectedValueException();
			}
			$data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
			$list = $data['ocs']['data'] ?? null;
			if (!is_array($list) || !array_is_list($list)) {
				throw new \UnexpectedValueException();
			}
			foreach ($list as $message) {
				if (is_array($message) && ($message['id'] ?? null) === $id && ($message['token'] ?? null) === $token) {
					if (!empty($message['deleted']) || ($message['messageType'] ?? '') === 'comment_deleted') {
						throw new AccessException(AccessException::NOT_FOUND, deletedMessage: true);
					}
					return $message;
				}
			}
		} catch (AccessException $e) {
			throw $e;
		} catch (\Throwable) {
			throw new AccessException(AccessException::TALK_UNAVAILABLE);
		}
		throw new AccessException(AccessException::NOT_FOUND);
	}

	/**
	 * Posts $text as the caller, quoting $replyTo.
	 *
	 * @return array<string, mixed>|null the new message, or null when Talk refused it
	 * @throws AccessException when Talk did not say whether it took the message
	 */
	public function postMessage(string $token, string $authorization, string $text, int $replyTo, string $referenceId): ?array {
		return $this->write('post', $token, '', $authorization,
			['message' => $text, 'replyTo' => $replyTo, 'referenceId' => $referenceId]);
	}

	/**
	 * Replaces the text of the caller's own message.
	 *
	 * @return array<string, mixed>|null the edited message, or null when Talk refused the edit
	 * @throws AccessException when Talk did not say whether it saved the edit
	 */
	public function editMessage(string $token, string $authorization, int $id, string $text): ?array {
		$notice = $this->write('put', $token, '/' . $id, $authorization, ['message' => $text]);
		return $notice === null ? null : $notice['parent'] ?? throw new AccessException(AccessException::TALK_UNAVAILABLE);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>|null
	 */
	private function write(string $method, string $token, string $path, string $authorization, array $body): ?array {
		$origin = $this->origin();
		if ($origin === null || !preg_match(RoomAccess::TOKEN_PATTERN, $token)
			|| !preg_match('/^(Basic|Bearer) [A-Za-z0-9+\/=._~-]+$/D', $authorization)) {
			return null;
		}
		try {
			$response = $this->clientService->newClient()->$method(
				$origin . '/ocs/v2.php/apps/spreed/api/v1/chat/' . $token . $path,
				$this->options($authorization) + ['json' => $body]);
			$status = $response->getStatusCode();
			$content = $response->getBody();
		} catch (\Throwable $e) {
			$this->logger->info('Talk message for a photo note failed: ' . $e::class, ['app' => 'owntalk_extensions']);
			throw new AccessException(AccessException::TALK_UNAVAILABLE);
		}
		if ($status >= 300 && $status < 500) {
			$this->logger->info('Talk did not take a photo note message: HTTP ' . $status, ['app' => 'owntalk_extensions']);
			return null;
		}
		$data = \is_string($content) && \strlen($content) <= self::MAX_PARTICIPANTS_BYTES
			? json_decode($content, true, 32)['ocs']['data'] ?? null
			: null;
		if ($status < 200 || $status > 299 || !\is_array($data)) {
			throw new AccessException(AccessException::TALK_UNAVAILABLE);
		}
		return $data;
	}

	/** @return array<string, mixed> */
	private function options(string $authorization): array {
		return [
			'headers' => [
				'Authorization' => $authorization,
				'OCS-APIRequest' => 'true',
				'Accept' => 'application/json',
			],
			'timeout' => 3,
			'connect_timeout' => 2,
			'allow_redirects' => false,
			'http_errors' => false,
			// An empty proxy disables the instance-wide "proxy" setting for this call.
			'proxy' => '',
			'nextcloud' => ['allow_local_address' => true],
		];
	}

	/**
	 * @return array{status: 'ok', data: array<string, mixed>}|array{status: 'not_member'}|array{status: 'unavailable'}
	 */
	private function fetch(string $origin, string $token, string $authorization, string $userId): array {
		try {
			$response = $this->clientService->newClient()->get(
				$origin . '/ocs/v2.php/apps/spreed/api/v4/room/' . rawurlencode($token),
				$this->options($authorization),
			);
		} catch (\Throwable $e) {
			$this->logger->warning('Talk OCS role lookup failed: ' . $e::class, ['app' => 'owntalk_extensions']);
			return ['status' => 'unavailable'];
		}

		$status = $response->getStatusCode();
		if ($status === 404) {
			return ['status' => 'not_member'];
		}
		$body = $response->getBody();
		if ($status !== 200 || !\is_string($body) || \strlen($body) > self::MAX_BODY_BYTES) {
			return ['status' => 'unavailable'];
		}

		try {
			$json = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return ['status' => 'unavailable'];
		}
		$data = $json['ocs']['data'] ?? null;
		if (!\is_array($data) || ($data['token'] ?? null) !== $token
			|| !\is_int($data['type'] ?? null) || !\is_int($data['participantType'] ?? null)) {
			return ['status' => 'unavailable'];
		}
		if (($data['actorType'] ?? null) !== 'users' || ($data['actorId'] ?? null) !== $userId) {
			$this->logger->warning('Talk OCS answered for a different actor', ['app' => 'owntalk_extensions']);
			return ['status' => 'unavailable'];
		}
		return ['status' => 'ok', 'data' => $data];
	}
}
