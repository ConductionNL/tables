<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Migration\DeleteLinkSharesOfDeletedPages;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Migration\IOutput;

class DeleteLinkSharesOfDeletedPagesTest extends DatabaseTestCase {
	private DeleteLinkSharesOfDeletedPages $step;

	protected function setUp(): void {
		parent::setUp();
		// the step deletes every leftover it finds; rolling back keeps the instance as it was
		$this->connectionAdapter->beginTransaction();
		$this->step = new DeleteLinkSharesOfDeletedPages($this->connectionAdapter);
	}

	protected function tearDown(): void {
		$this->connectionAdapter->rollBack();
		parent::tearDown();
	}

	public function testOnlyTheLinkSharesOfDeletedPagesGoAndASecondRunChangesNothing(): void {
		$page = new Page();
		$page->setContextId(1);
		$page->setPageType(Page::TYPE_FORM);
		$page->setSlug('request');
		$livePage = (new PageMapper($this->connectionAdapter))->insert($page)->getId();
		$gonePage = $livePage + 100000;

		$liveShare = $this->share('page', $livePage);
		$goneShare = $this->share('page', $gonePage);
		$tableShare = $this->share('table', $gonePage);

		$this->step->run($this->createMock(IOutput::class));

		$this->assertSame([$liveShare, $tableShare], $this->remaining([$liveShare, $goneShare, $tableShare]));

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('0 link shares of deleted form pages were deleted.');
		$this->step->run($output);

		$this->assertSame([$liveShare, $tableShare], $this->remaining([$liveShare, $goneShare, $tableShare]));
	}

	private function share(string $nodeType, int $nodeId): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_shares')
			->values([
				'sender' => $qb->createNamedParameter('alice'),
				'receiver' => $qb->createNamedParameter(''),
				'receiver_type' => $qb->createNamedParameter('link'),
				'node_id' => $qb->createNamedParameter($nodeId, IQueryBuilder::PARAM_INT),
				'node_type' => $qb->createNamedParameter($nodeType),
				'created_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
				'last_edit_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
			])
			->executeStatement();
		return $qb->getLastInsertId();
	}

	/**
	 * @param list<int> $shareIds
	 * @return list<int> the ids among them that still exist, in order
	 */
	private function remaining(array $shareIds): array {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select('id')
			->from('tables_shares')
			->where($qb->expr()->in('id', $qb->createNamedParameter($shareIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('id');
		$result = $qb->executeQuery();
		$ids = array_map('intval', $result->fetchFirstColumn());
		$result->closeCursor();
		return $ids;
	}
}
