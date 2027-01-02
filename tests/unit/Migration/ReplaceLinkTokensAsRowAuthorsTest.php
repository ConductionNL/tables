<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Db\Share;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Migration\ReplaceLinkTokensAsRowAuthors;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Migration\IOutput;

class ReplaceLinkTokensAsRowAuthorsTest extends DatabaseTestCase {
	private const FORM_TOKEN = 'FormToken1234567';
	private const LINK_TOKEN = 'LinkToken1234567';
	private const GONE_TOKEN = 'GoneToken1234567';

	private ReplaceLinkTokensAsRowAuthors $step;

	protected function setUp(): void {
		parent::setUp();
		// the step rewrites every row it finds; rolling back keeps the instance as it was
		$this->connectionAdapter->beginTransaction();
		$this->step = new ReplaceLinkTokensAsRowAuthors(
			$this->connectionAdapter,
			new ColumnsHelper($this->createMock(UserHelper::class), $this->createMock(CircleHelper::class)),
		);
	}

	protected function tearDown(): void {
		$this->connectionAdapter->rollBack();
		parent::tearDown();
	}

	public function testATokenAsRowAuthorBecomesTheFixedPublicAuthorAndASecondRunChangesNothing(): void {
		$this->share('page', self::FORM_TOKEN);
		$this->share('table', self::LINK_TOKEN);
		$form = $this->sleeve('public-' . self::FORM_TOKEN, 'public-' . self::FORM_TOKEN);
		$link = $this->sleeve('alice', 'public-' . self::LINK_TOKEN);
		$gone = $this->sleeve('public-' . self::GONE_TOKEN, 'alice');
		$user = $this->sleeve('public-bob', 'public-bob');
		$cell = $this->textCell($link, 'public-' . self::LINK_TOKEN);

		$this->step->run($this->createMock(IOutput::class));

		$this->assertSame([Share::ROW_AUTHOR_FORM, Share::ROW_AUTHOR_FORM], $this->authors($form));
		$this->assertSame(['alice', Share::ROW_AUTHOR_LINK], $this->authors($link));
		$this->assertSame([Share::ROW_AUTHOR_LINK, 'alice'], $this->authors($gone));
		$this->assertSame(['public-bob', 'public-bob'], $this->authors($user));
		$this->assertSame(Share::ROW_AUTHOR_LINK, $this->cellEditor($cell));

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('0 row authors that were a link token were replaced.');
		$this->step->run($output);
	}

	private function share(string $nodeType, string $token): void {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_shares')
			->values([
				'sender' => $qb->createNamedParameter('alice'),
				'receiver' => $qb->createNamedParameter(''),
				'receiver_type' => $qb->createNamedParameter('link'),
				'node_id' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'node_type' => $qb->createNamedParameter($nodeType),
				'token' => $qb->createNamedParameter($token),
				'created_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
				'last_edit_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
			])
			->executeStatement();
	}

	private function sleeve(string $createdBy, string $lastEditBy): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_row_sleeves')
			->values([
				'table_id' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'created_by' => $qb->createNamedParameter($createdBy),
				'created_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
				'last_edit_by' => $qb->createNamedParameter($lastEditBy),
				'last_edit_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
			])
			->executeStatement();
		return $qb->getLastInsertId();
	}

	private function textCell(int $rowId, string $lastEditBy): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_row_cells_text')
			->values([
				'column_id' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'row_id' => $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT),
				'value' => $qb->createNamedParameter('x'),
				'last_edit_by' => $qb->createNamedParameter($lastEditBy),
				'last_edit_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
			])
			->executeStatement();
		return $qb->getLastInsertId();
	}

	/**
	 * @return array{0: string, 1: string} created_by and last_edit_by of the row
	 */
	private function authors(int $rowId): array {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select('created_by', 'last_edit_by')->from('tables_row_sleeves')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();
		return [$row['created_by'], $row['last_edit_by']];
	}

	private function cellEditor(int $cellId): string {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select('last_edit_by')->from('tables_row_cells_text')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($cellId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$value = (string)$result->fetchOne();
		$result->closeCursor();
		return $value;
	}
}
