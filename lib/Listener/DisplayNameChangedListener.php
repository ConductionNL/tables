<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Listener;

use OCA\Circles\Events\CircleEditedEvent;
use OCA\Tables\BackgroundJob\ReindexUsergroupCellsJob;
use OCA\Tables\Constants\UsergroupType;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupChangedEvent;
use OCP\User\Events\UserChangedEvent;

/**
 * User and group cells are found by display name, so a changed display name queues rebuilding
 * the search index of the cells that hold that user, group or team. Searches find the old name
 * until the job ran. A team is reindexed after any edit, as its event does not say what changed.
 *
 * @template-implements IEventListener<Event>
 */
final class DisplayNameChangedListener implements IEventListener {
	public function __construct(
		private readonly IJobList $jobList,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserChangedEvent && $event->getFeature() === 'displayName') {
			$this->jobList->add(ReindexUsergroupCellsJob::class, ['type' => UsergroupType::USER, 'id' => $event->getUser()->getUID()]);
		} elseif ($event instanceof GroupChangedEvent && $event->getFeature() === 'displayName') {
			$this->jobList->add(ReindexUsergroupCellsJob::class, ['type' => UsergroupType::GROUP, 'id' => $event->getGroup()->getGID()]);
		} elseif ($event instanceof CircleEditedEvent) {
			$this->jobList->add(ReindexUsergroupCellsJob::class, ['type' => UsergroupType::CIRCLE, 'id' => $event->getFederatedEvent()->getCircle()->getSingleId()]);
		}
	}
}
