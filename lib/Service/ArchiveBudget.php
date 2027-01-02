<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Errors\BadRequestError;

/**
 * Counts what goes into an application ZIP against the limits of reading one, so an
 * export never makes a ZIP the import refuses.
 */
final class ArchiveBudget {
	private int $entries = 0;
	private int $unpacked = 0;
	private int $json = 0;

	public function __construct(
		private readonly int $maxEntries,
		private readonly int $maxUnpacked,
		private readonly int $maxJson,
	) {
	}

	/**
	 * Counts a JSON entry and returns it.
	 *
	 * @throws BadRequestError when it exceeds a limit
	 */
	public function json(string $contents): string {
		$this->json += strlen($contents);
		if ($this->json > $this->maxJson) {
			throw new BadRequestError('The application archive would hold more data than the size limit');
		}
		$this->add(strlen($contents));
		return $contents;
	}

	/**
	 * Counts a file of this size.
	 *
	 * @throws BadRequestError when it exceeds a limit
	 */
	public function file(int $size): void {
		$this->add($size);
	}

	/**
	 * @throws BadRequestError
	 */
	private function add(int $size): void {
		$this->entries++;
		$this->unpacked += $size;
		if ($this->entries > $this->maxEntries) {
			throw new BadRequestError('The application archive would hold more files than the limit');
		}
		if ($this->unpacked > $this->maxUnpacked) {
			throw new BadRequestError('The application archive would unpack to more than the size limit');
		}
	}
}
