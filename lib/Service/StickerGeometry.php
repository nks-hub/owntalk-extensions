<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Service;

use OCA\OwnTalkExtensions\Exception\RoomToolException;

final class StickerGeometry {
	public const MAX_TARGETS = 25;
	public const MAX_PER_TARGET = 12;

	/** @return list<int> */
	public static function targets(mixed $targetIds): array {
		if ($targetIds === '') {
			return [];
		}
		if (!is_string($targetIds) || strlen($targetIds) > 20 * self::MAX_TARGETS) {
			throw new RoomToolException(400);
		}
		$values = explode(',', $targetIds, self::MAX_TARGETS + 1);
		if (count($values) > self::MAX_TARGETS) {
			throw new RoomToolException(400);
		}
		$ids = [];
		foreach ($values as $value) {
			$id = self::positiveId($value);
			$ids[$id] = $id;
		}
		return array_values($ids);
	}

	public static function positiveId(mixed $value): int {
		$id = (is_int($value) || is_string($value))
			? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
			: false;
		if ($id === false || (string)$id !== (string)$value) {
			throw new RoomToolException(400);
		}
		return $id;
	}

	private static function number(mixed $value, float $min, float $max): float {
		if (!(is_int($value) || is_float($value)) || !is_finite($value) || $value < $min || $value > $max) {
			throw new RoomToolException(400);
		}
		return $value;
	}

	public static function position(mixed $x, mixed $y, mixed $scale, mixed $rotation): array {
		return [
			'x' => self::number($x, 0, 1),
			'y' => self::number($y, 0, 1),
			'scale' => self::number($scale, 0.05, 1),
			'rotation' => self::number($rotation, -180, 180),
		];
	}
}
