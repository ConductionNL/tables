<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Command;

use OCA\Tables\Db\TableMapper;
use OCA\Tables\Service\SearchIndexService;
use OCP\AppFramework\Db\DoesNotExistException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ReindexSearch extends Command {
	public function __construct(
		private readonly SearchIndexService $searchIndexService,
		private readonly TableMapper $tableMapper,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->setName('tables:search:reindex')
			->setDescription('Rebuild the search index of tables')
			->addArgument('table-ids', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Ids of the tables to rebuild; all tables when none are given');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$tableIds = array_map(intval(...), (array)$input->getArgument('table-ids'));
		if ($tableIds === []) {
			$tableIds = array_map(static fn ($table): int => (int)$table->getId(), $this->tableMapper->findAll());
		}
		$exitCode = 0;
		foreach ($tableIds as $tableId) {
			try {
				$this->tableMapper->find($tableId);
			} catch (DoesNotExistException) {
				$output->writeln(sprintf('<error>Table %d does not exist</error>', $tableId));
				$exitCode = 1;
				continue;
			}
			$started = microtime(true);
			$this->searchIndexService->reindexTable($tableId);
			$output->writeln(sprintf('Table %d indexed in %.1f s', $tableId, microtime(true) - $started));
		}
		return $exitCode;
	}
}
