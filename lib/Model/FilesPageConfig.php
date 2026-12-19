<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use OCA\Tables\Db\Page;
use OCA\Tables\Errors\BadRequestError;

/**
 * The config of a files page: the file id of the folder it shows, or null while no
 * folder is chosen. The page reads the folder as the reader, so whether the reader may
 * see it is decided when the page is shown, not here.
 */
final class FilesPageConfig implements PageConfig {
	private const SHAPE = 'The config of a files page is {fileId}, the file id of a folder, or null while no folder is chosen.';

	private function __construct(
		public readonly ?int $fileId,
	) {
	}

	/**
	 * @throws BadRequestError
	 */
	public static function fromInputArray(mixed $config): self {
		if (!is_array($config) || !array_key_exists('fileId', $config) || count($config) !== 1) {
			throw new BadRequestError(self::SHAPE);
		}
		$fileId = $config['fileId'];
		if ($fileId !== null && (!is_int($fileId) || $fileId < 1)) {
			throw new BadRequestError(self::SHAPE);
		}
		return new self($fileId);
	}

	/**
	 * A files page without a folder.
	 */
	public static function empty(): self {
		return new self(null);
	}

	public function pageType(): string {
		return Page::TYPE_FILES;
	}

	/**
	 * @return array{fileId: ?int}
	 */
	public function toArray(): array {
		return ['fileId' => $this->fileId];
	}
}
