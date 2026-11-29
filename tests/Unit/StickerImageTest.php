<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 NKS Hub
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OwnTalkExtensions\Tests\Unit;

use OCA\OwnTalkExtensions\Exception\RoomToolException;
use OCA\OwnTalkExtensions\Service\StickerImage;
use PHPUnit\Framework\TestCase;

final class StickerImageTest extends TestCase {
	private function chunk(string $type, string $bytes): string {
		return pack('N', strlen($bytes)) . $type . $bytes . hash('crc32b', $type . $bytes, true);
	}

	private function image(int $width = 2, ?int $frames = null, bool $brokenFrame = false): string {
		$encoded = "\x89PNG\r\n\x1a\n" . $this->chunk('IHDR', pack('NNCCCCC', $width, 1, 8, 6, 0, 0, 0));
		$data = gzcompress("\0" . str_repeat("\0\xff\0\xff", $width));
		if ($frames !== null) {
			$encoded .= $this->chunk('acTL', pack('NN', $frames, 0));
			$sequence = 0;
			for ($i = 0; $i < $frames; $i++) {
				$encoded .= $this->chunk('fcTL', pack('NNNNNnnCC', $sequence++, $width, 1, 0, 0, 1, 10, 0, 0));
				$encoded .= $i === 0 ? $this->chunk('IDAT', $data)
					: $this->chunk('fdAT', pack('N', $sequence++) . ($brokenFrame ? 'damaged pixels' : $data));
			}
		} else {
			$encoded .= $this->chunk('IDAT', $data);
		}
		return $encoded . $this->chunk('IEND', '');
	}

	public function testKeepsTheOriginalBytesAtStaticAndAnimatedLimits(): void {
		foreach ([$this->image(1024), $this->image(512, 32)] as $png) {
			self::assertSame($png, StickerImage::decode(hash('sha256', $png), base64_encode($png)));
		}
	}

	public function testRejectsDamagedOrOversizedImages(): void {
		$valid = $this->image();
		$badCrc = $valid;
		$badCrc[27] = chr(ord($badCrc[27]) ^ 1);
		foreach ([$this->image(1025), $this->image(513, 2), $this->image(2, 33),
			$this->image(2, 2, true), $badCrc, substr($valid, 0, -1), $valid . 'trailing'] as $bad) {
			try {
				StickerImage::decode(hash('sha256', $bad), base64_encode($bad));
				self::fail('Invalid PNG was accepted');
			} catch (RoomToolException $error) {
				self::assertSame(422, $error->status);
			}
		}
	}

	public function testRequiresAMatchingDigest(): void {
		$this->expectException(RoomToolException::class);
		StickerImage::decode(str_repeat('0', 64), base64_encode($this->image()));
	}
}
