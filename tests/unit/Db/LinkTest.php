<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Link;
use PHPUnit\Framework\TestCase;

class LinkTest extends TestCase {
	public function testBothEndsAreNamedAndHashed(): void {
		$link = new Link();
		$link->setEnds('tables_row', '12', 'mail-message', '<abc@example.org>');

		$this->assertSame('tables_row', $link->getSourceType());
		$this->assertSame('12', $link->getSourceId());
		$this->assertSame(sha1("tables_row\0" . '12'), $link->getSourceHash());
		$this->assertSame('mail-message', $link->getTargetType());
		$this->assertSame('<abc@example.org>', $link->getTargetId());
		$this->assertSame(Link::objectHash('mail-message', '<abc@example.org>'), $link->getTargetHash());
	}

	public function testTheHashTellsTypeAndIdApart(): void {
		$this->assertNotSame(Link::objectHash('file', '12'), Link::objectHash('tables_row', '12'));
		// the separator keeps "a" + "b1" apart from "ab" + "1"
		$this->assertNotSame(Link::objectHash('a', 'b1'), Link::objectHash('ab', '1'));
		$this->assertSame(40, strlen(Link::objectHash('mail-message', str_repeat('x', 2000))));
	}

	public function testTheSummaryIsReadAsAnArray(): void {
		$link = new Link();
		$this->assertSame([], $link->getSummaryArray());
		$link->setSummary('{"subject":"Permit 12","from":"jane@example.org"}');
		$this->assertSame(['subject' => 'Permit 12', 'from' => 'jane@example.org'], $link->getSummaryArray());
		$link->setSummary('not json');
		$this->assertSame([], $link->getSummaryArray());
	}

	public function testTheApiFormLeavesTheHashesOut(): void {
		$link = new Link();
		$link->setId(7);
		$link->setEnds('tables_row', '12', 'mail-message', '<abc@example.org>');
		$link->setLinkType(Link::TYPE_CORRESPONDENCE);
		$link->setSummary('{"subject":"Permit 12"}');
		$link->setCreatedBy('jane');
		$link->setCreatedAt('2026-12-19 05:00:00');

		$this->assertSame([
			'id' => 7,
			'sourceType' => 'tables_row',
			'sourceId' => '12',
			'targetType' => 'mail-message',
			'targetId' => '<abc@example.org>',
			'linkType' => 'correspondence',
			'note' => null,
			'summary' => ['subject' => 'Permit 12'],
			'url' => null,
			'direction' => 'outgoing',
			'createdBy' => 'jane',
			'createdAt' => '2026-12-19 05:00:00',
		], $link->jsonSerialize());
	}

	public function testAnEmptySummaryIsSentAsAnObject(): void {
		$link = new Link();
		$link->setEnds('tables_row', '12', 'deck-card', '4');

		$this->assertInstanceOf(\stdClass::class, $link->jsonSerialize()['summary']);
		$this->assertStringContainsString('"summary":{}', json_encode($link->jsonSerialize()));
	}
}
