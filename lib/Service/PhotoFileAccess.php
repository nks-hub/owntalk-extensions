<?php

declare(strict_types=1);

namespace OCA\OwnTalkExtensions\Service;

use OCP\Files\File;
use OCP\Files\IRootFolder;

class PhotoFileAccess {
	public function __construct(private IRootFolder $root) {
	}

	public function forUser(string $owner, int $id): ?File {
		$node = $this->root->getUserFolder($owner)->getFirstNodeById($id);
		return $node instanceof File ? $node : null;
	}

	public function relativePathForUser(string $owner, File $file): ?string {
		$path = $this->root->getUserFolder($owner)->getRelativePath($file->getPath());
		if (!is_string($path) || str_contains($path, '\\') || str_contains($path, "\0")) {
			return null;
		}
		$relative = str_starts_with($path, '/') ? substr($path, 1) : $path;
		return array_intersect(explode('/', $relative), ['', '.', '..']) === [] ? $relative : null;
	}
}
