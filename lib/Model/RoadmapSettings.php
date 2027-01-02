<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\TextHelper;

/**
 * The settings of a features and roadmap page: a list of features and a list of roadmap
 * items, each with a title, a description and, for roadmap items, a status.
 */
final class RoadmapSettings {
	public const STATUSES = ['inProgress', 'planned', 'done'];
	public const MAX_ENTRIES = 100;
	public const DESCRIPTION_MAX_LENGTH = 2000;

	/**
	 * Check the settings given for a page and return them in the form that is stored.
	 *
	 * @param mixed $settings the decoded settings: `features` and `roadmap` lists of entries
	 * @return array{features: list<array{title: string, description: string}>, roadmap: list<array{title: string, description: string, status: string}>}
	 * @throws BadRequestError
	 */
	public static function normalize(mixed $settings): array {
		if (!is_array($settings) || array_is_list($settings) && $settings !== []) {
			throw new BadRequestError('The settings of a roadmap page are an object with the lists features and roadmap.');
		}
		$features = [];
		foreach (self::entries($settings['features'] ?? [], 'features') as $entry) {
			$features[] = ['title' => $entry['title'], 'description' => $entry['description']];
		}
		$roadmap = [];
		foreach (self::entries($settings['roadmap'] ?? [], 'roadmap') as $entry) {
			$status = $entry['status'] ?? 'planned';
			if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
				throw new BadRequestError('A roadmap item has the status ' . implode(', ', self::STATUSES) . '.');
			}
			$roadmap[] = ['title' => $entry['title'], 'description' => $entry['description'], 'status' => $status];
		}
		return ['features' => $features, 'roadmap' => $roadmap];
	}

	/**
	 * @return list<array{title: string, description: string, status?: mixed}>
	 * @throws BadRequestError
	 */
	private static function entries(mixed $list, string $name): array {
		if (!is_array($list) || !array_is_list($list)) {
			throw new BadRequestError('The ' . $name . ' of a roadmap page are a list.');
		}
		if (count($list) > self::MAX_ENTRIES) {
			throw new BadRequestError('A roadmap page holds at most ' . self::MAX_ENTRIES . ' ' . $name . '.');
		}
		$entries = [];
		foreach ($list as $index => $entry) {
			if (!is_array($entry) || !is_string($entry['title'] ?? null)) {
				throw new BadRequestError('Entry ' . $index . ' of ' . $name . ' needs a title.');
			}
			try {
				$title = TextHelper::optional($entry['title'], TextHelper::TITLE_MAX_LENGTH);
			} catch (\InvalidArgumentException) {
				$title = '';
			}
			if ($title === null || $title === '') {
				throw new BadRequestError('Entry ' . $index . ' of ' . $name . ' needs a title of 1 to ' . TextHelper::TITLE_MAX_LENGTH . ' characters.');
			}
			$description = $entry['description'] ?? '';
			if (!is_string($description) || mb_strlen($description) > self::DESCRIPTION_MAX_LENGTH) {
				throw new BadRequestError('The description of entry ' . $index . ' of ' . $name . ' is text of at most ' . self::DESCRIPTION_MAX_LENGTH . ' characters.');
			}
			$entries[] = ['title' => $title, 'description' => $description] + (isset($entry['status']) ? ['status' => $entry['status']] : []);
		}
		return $entries;
	}
}
