<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Service;

use OCA\OwnTalkExtensions\Exception\RoomToolException;

final class StickerImage {
	public const MAX_BYTES = 2 * 1024 * 1024;
	private const PNG = "\x89PNG\r\n\x1a\n";

	public static function decode(string $id, string $encoded): string {
		if (strlen($encoded) > 4 * (int)ceil(self::MAX_BYTES / 3)) {
			throw new RoomToolException(413);
		}
		$image = base64_decode($encoded, true);
		if ($image === false || !str_starts_with($image, self::PNG) || hash('sha256', $image) !== $id) {
			throw new RoomToolException(422);
		}
		if (strlen($image) > self::MAX_BYTES) {
			throw new RoomToolException(413);
		}
		if (!function_exists('imagecreatefromstring')) {
			throw new RoomToolException(503);
		}

		self::validate($image);
		return $image;
	}

	private static function validate(string $image): void {
		$end = strlen($image);
		$offset = 8;
		$header = null;
		$palette = '';
		$declared = null;
		$frames = $sequence = 0;
		$frame = null;
		$data = '';
		$idat = $defaultFrame = $finished = false;
		while ($offset + 12 <= $end && !$finished) {
			$length = unpack('N', substr($image, $offset, 4))[1];
			if ($length > $end - $offset - 12) {
				throw new RoomToolException(422);
			}
			$type = substr($image, $offset + 4, 4);
			$value = substr($image, $offset + 8, $length);
			if (hash('crc32b', $type . $value, true) !== substr($image, $offset + 8 + $length, 4)
				|| ($header === null && $type !== 'IHDR')) {
				throw new RoomToolException(422);
			}
			$offset += 12 + $length;
			switch ($type) {
				case 'IHDR':
					if ($header !== null || $length !== 13) {
						throw new RoomToolException(422);
					}
					$header = $value;
					[$width, $height] = array_values(unpack('N2', $header));
					if (min($width, $height) < 1 || max($width, $height) > 1024) {
						throw new RoomToolException(422);
					}
					break;
				case 'PLTE':
				case 'tRNS':
					if ($idat || $length > 768) {
						throw new RoomToolException(422);
					}
					$palette .= self::chunk($type, $value);
					break;
				case 'acTL':
					if ($declared !== null || $idat || $length !== 8 || max($width, $height) > 512) {
						throw new RoomToolException(422);
					}
					$declared = unpack('N', $value)[1];
					if ($declared < 1 || $declared > 32) {
						throw new RoomToolException(422);
					}
					break;
				case 'fcTL':
					if ($declared === null || $length !== 26 || ++$frames > $declared) {
						throw new RoomToolException(422);
					}
					if ($frame !== null) {
						self::verifyFrame($frame, $palette, $data);
					}
					[$number, $w, $h, $x, $y] = array_values(unpack('N5', $value));
					$defaultFrame = !$idat;
					if ($number !== $sequence++ || min($w, $h) < 1 || $w + $x > $width || $h + $y > $height
						|| ord($value[24]) > 2 || ord($value[25]) > 1
						|| ($defaultFrame && ($frames !== 1 || $w !== $width || $h !== $height))) {
						throw new RoomToolException(422);
					}
					$frame = pack('NN', $w, $h) . substr($header, 8);
					$data = '';
					break;
				case 'IDAT':
					if ($frame !== null && !$defaultFrame) {
						throw new RoomToolException(422);
					}
					$idat = true;
					if ($defaultFrame) {
						$data .= $value;
					}
					break;
				case 'fdAT':
					if (!$idat || $frame === null || $defaultFrame || $length < 4 || unpack('N', $value)[1] !== $sequence++) {
						throw new RoomToolException(422);
					}
					$data .= substr($value, 4);
					break;
				case 'IEND':
					if (!$idat || $length !== 0 || $offset !== $end || ($declared !== null && $declared !== $frames)) {
						throw new RoomToolException(422);
					}
					if ($frame !== null) {
						self::verifyFrame($frame, $palette, $data);
					}
					$finished = true;
					break;
			}
		}
		if (!$finished || @imagecreatefromstring($image) === false) {
			throw new RoomToolException(422);
		}
	}

	private static function chunk(string $type, string $data): string {
		return pack('N', strlen($data)) . $type . $data . hash('crc32b', $type . $data, true);
	}

	// GD reads only the default PNG. Decode each APNG frame independently
	// with the original color type and palette before keeping its bytes.
	private static function verifyFrame(string $header, string $palette, string $data): void {
		if ($data === '' || @imagecreatefromstring(self::PNG . self::chunk('IHDR', $header) . $palette
			. self::chunk('IDAT', $data) . self::chunk('IEND', '')) === false) {
			throw new RoomToolException(422);
		}
	}
}
