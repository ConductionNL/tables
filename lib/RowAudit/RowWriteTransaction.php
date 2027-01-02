<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\RowAudit;

use OCA\Tables\Event\AbstractRowEvent;
use OCA\Tables\Listener\RowAuditListener;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;

/**
 * Stores a row change and its audit entry in one transaction, and announces the change
 * (events, activity, notifications) only once it is committed. Inside a transaction that
 * someone else opened, the announcements wait until that owner calls flush() after its
 * commit, or discard() after its rollback.
 */
class RowWriteTransaction {
	use TTransactional;

	/** @var list<callable(): void> */
	private array $pending = [];

	public function __construct(
		private readonly IDBConnection $db,
		private readonly RowAuditListener $audit,
	) {
	}

	/**
	 * @template T
	 * @param callable(): array{0: T, 1: ?AbstractRowEvent} $write stores the change and returns it with its event,
	 *                                                              or null when the change needs no audit entry
	 * @param callable(T, ?AbstractRowEvent): void $announce runs after the commit
	 * @return T
	 */
	public function run(callable $write, callable $announce): mixed {
		[$result, $event] = $this->atomic(function () use ($write): array {
			[$result, $event] = $write();
			if ($event !== null) {
				$this->audit->record($event);
			}
			return [$result, $event];
		}, $this->db);
		$this->afterCommit(static fn () => $announce($result, $event));
		return $result;
	}

	/**
	 * Runs the callback now, or after the commit of the transaction that is open.
	 *
	 * @param callable(): void $callback
	 */
	public function afterCommit(callable $callback): void {
		if ($this->db->inTransaction()) {
			$this->pending[] = $callback;
			return;
		}
		$callback();
	}

	/**
	 * Runs what waited for the commit, once no transaction is open any more.
	 */
	public function flush(): void {
		if ($this->db->inTransaction()) {
			return;
		}
		$pending = $this->pending;
		$this->pending = [];
		foreach ($pending as $callback) {
			$callback();
		}
	}

	/**
	 * Drops what waited for a commit that was rolled back.
	 */
	public function discard(): void {
		$this->pending = [];
	}
}
