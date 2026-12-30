<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\ResponseDefinitions;
use OCP\Contacts\IManager;
use Psr\Log\LoggerInterface;

/**
 * Looks up contacts by their vCard UID in the address books of the signed-in user, through
 * the server's contacts interface. Accounts of the system address book are left out: the
 * usergroup column covers those.
 *
 * The contacts interface only reaches the address books of the user of the current
 * request, so a lookup for any other user reads as unavailable.
 *
 * @psalm-import-type TablesContact from ResponseDefinitions
 */
class ContactService {
	public const MAX_UID_LENGTH = 255;

	/** @var array<string, TablesContact> */
	private array $cache = [];

	public function __construct(
		private readonly IManager $contactsManager,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Whether a value can be a UID: a string of at most MAX_UID_LENGTH bytes without
	 * whitespace, control characters or angle brackets.
	 */
	public static function isWellFormedUid(mixed $uid): bool {
		return is_string($uid)
			&& $uid !== ''
			&& strlen($uid) <= self::MAX_UID_LENGTH
			&& preg_match('/[\s<>\x00-\x1F\x7F]/', $uid) !== 1;
	}

	/**
	 * The contact with this UID as the user sees it; unavailable when the user cannot read it
	 * or it no longer exists.
	 *
	 * @return TablesContact
	 */
	public function find(string $userId, string $uid): array {
		$cacheKey = $userId . "\n" . $uid;
		if (isset($this->cache[$cacheKey])) {
			return $this->cache[$cacheKey];
		}
		$contact = $this->unavailable($uid);
		if ($userId !== '' && self::isWellFormedUid($uid)) {
			foreach ($this->query($uid, ['UID'], ['wildcard' => false, 'limit' => 5]) as $result) {
				if (($result['UID'] ?? null) === $uid) {
					$found = $this->contactFromResult($result);
					if ($found !== null) {
						$contact = $found;
						break;
					}
				}
			}
		}
		return $this->cache[$cacheKey] = $contact;
	}

	/**
	 * Replaces the UIDs in the contact cells of a serialized row by the contacts as the user
	 * sees them.
	 *
	 * @param array{data?: mixed, ...} $row
	 * @param list<int> $columnIds the contact columns of the row
	 * @return array{data?: mixed, ...}
	 */
	public function resolveCells(array $row, array $columnIds, string $userId): array {
		if ($columnIds === [] || !is_array($row['data'] ?? null)) {
			return $row;
		}
		foreach ($row['data'] as $index => $cell) {
			if (is_array($cell) && in_array($cell['columnId'] ?? null, $columnIds, true) && is_string($cell['value'] ?? null) && $cell['value'] !== '') {
				$row['data'][$index]['value'] = $this->find($userId, $cell['value']);
			}
		}
		return $row;
	}

	/**
	 * Contacts whose name, organisation or email address contains the term, as the Contacts
	 * menu searches them, for a picker.
	 *
	 * @return list<TablesContact>
	 */
	public function search(string $userId, string $term, int $limit): array {
		if ($userId === '' || $limit < 1) {
			return [];
		}
		$contacts = [];
		foreach ($this->query($term, ['FN', 'ORG', 'EMAIL', 'NICKNAME'], ['limit' => $limit * 2]) as $result) {
			$uid = $result['UID'] ?? null;
			if (!is_string($uid) || isset($contacts[$uid])) {
				continue;
			}
			$contact = $this->contactFromResult($result);
			if ($contact !== null) {
				$contacts[$uid] = $this->cache[$userId . "\n" . $uid] = $contact;
			}
			if (count($contacts) >= $limit) {
				break;
			}
		}
		return array_values($contacts);
	}

	/**
	 * @param list<string> $properties
	 * @param array<string, mixed> $options
	 * @return list<array<array-key, mixed>>
	 */
	private function query(string $pattern, array $properties, array $options): array {
		if (!$this->contactsManager->isEnabled()) {
			return [];
		}
		try {
			return array_values(array_filter($this->contactsManager->search($pattern, $properties, $options), 'is_array'));
		} catch (\Throwable $e) {
			$this->logger->warning('Could not search the address books: ' . $e->getMessage(), ['exception' => $e]);
			return [];
		}
	}

	/**
	 * @param array<array-key, mixed> $result one search result of the contacts interface
	 * @return TablesContact|null
	 */
	private function contactFromResult(array $result): ?array {
		$uid = $result['UID'] ?? null;
		if (!is_string($uid) || ($result['isLocalSystemBook'] ?? false) === true) {
			return null;
		}
		$email = $result['EMAIL'] ?? null;
		if (is_array($email)) {
			$email = $email[0] ?? null;
			if (is_array($email)) {
				$email = $email['value'] ?? null;
			}
		}
		return [
			'uid' => $uid,
			'available' => true,
			'displayName' => $this->text($result['FN'] ?? null),
			'organisation' => $this->text($result['ORG'] ?? null),
			'email' => $this->text($email),
		];
	}

	/**
	 * @return TablesContact
	 */
	private function unavailable(string $uid): array {
		return ['uid' => $uid, 'available' => false, 'displayName' => null, 'organisation' => null, 'email' => null];
	}

	private function text(mixed $value): ?string {
		return is_scalar($value) && (string)$value !== '' ? (string)$value : null;
	}
}
