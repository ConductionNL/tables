<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Model\RowDataInput;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\IAppConfig;

/**
 * Creates one row from a public link share of a form page. The share allows
 * submitting only: it never reads, changes or deletes rows.
 */
class PublicFormService {
	public const SHARE_NODE_TYPE = 'page';
	public const CONFIG_KEY = 'public_forms_enabled';
	/** The column fields a visitor needs to fill a field; not who made the column or when. */
	private const PUBLIC_COLUMN_KEYS = [
		'id', 'title', 'type', 'subtype', 'mandatory', 'description',
		'numberDefault', 'numberMin', 'numberMax', 'numberDecimals', 'numberPrefix', 'numberSuffix',
		'textDefault', 'textAllowedPattern', 'textMaxLength',
		'selectionOptions', 'selectionDefault', 'datetimeDefault',
	];

	public function __construct(
		private readonly PageMapper $pageMapper,
		private readonly ColumnMapper $columnMapper,
		private readonly PageService $pageService,
		private readonly RowService $rowService,
		private readonly ShareService $shareService,
		private readonly IAppConfig $appConfig,
		private readonly PermissionsService $permissionsService,
	) {
	}

	public function isEnabled(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::CONFIG_KEY, false);
	}

	/**
	 * Shares a form page of an application by link, for submitting only.
	 *
	 * @throws NotFoundError when public forms are off, or the page is no form page of the application
	 * @throws BadRequestError when the form lists a column a visitor may not fill or cannot fill
	 * @throws PermissionError when link sharing is not allowed
	 * @throws InternalError
	 * @throws Exception
	 */
	public function share(int $contextId, int $pageId, ?string $password): Share {
		if (!$this->isEnabled()) {
			throw new NotFoundError('Public forms are turned off');
		}
		$page = $this->pageService->find($contextId, $pageId);
		if ($page['pageType'] !== Page::TYPE_FORM) {
			throw new NotFoundError('Page ' . $pageId . ' is not a form page');
		}
		$this->publicColumns($this->pageMapper->findById($pageId)->getFormConfig(), true);
		return $this->shareService->createFormLinkShare($pageId, $password);
	}

	/**
	 * The links of a form page of an application.
	 *
	 * @return Share[]
	 * @throws NotFoundError when the page is no form page of the application
	 * @throws InternalError
	 * @throws Exception
	 */
	public function links(int $contextId, int $pageId): array {
		$this->formPage($contextId, $pageId);
		return $this->shareService->findFormLinkShares($pageId);
	}

	/**
	 * Deletes one link of a form page of an application.
	 *
	 * @throws NotFoundError when the page is no form page of the application, or the share is no link of it
	 * @throws InternalError
	 * @throws Exception
	 */
	public function deleteLink(int $contextId, int $pageId, int $shareId): void {
		$this->formPage($contextId, $pageId);
		$this->shareService->deleteFormLinkShare($pageId, $shareId);
	}

	/**
	 * @throws NotFoundError when the page is no form page of the application
	 * @throws Exception
	 */
	private function formPage(int $contextId, int $pageId): void {
		$page = $this->pageService->find($contextId, $pageId);
		if ($page['pageType'] !== Page::TYPE_FORM) {
			throw new NotFoundError('Page ' . $pageId . ' is not a form page');
		}
	}

	/**
	 * Creates the row the visitor sent. Only the columns the form lists are taken;
	 * any other key is refused.
	 *
	 * @param array<array-key, mixed> $data Cell values keyed by column id
	 * @throws NotFoundError when public forms are off, or the share is not one of a form page
	 * @throws PermissionError when the share does not allow submitting
	 * @throws BadRequestError when the data names a column the form does not list, or the form lists a column a visitor may not fill
	 */
	public function submit(Share $share, array $data): void {
		$page = $this->formPageOf($share);
		$tableId = $this->pageService->assertTableNodeOfApplication($page->getContextId(), (int)$page->getNodeRelId());

		$formColumns = [];
		foreach ($this->publicColumns($page->getFormConfig()) as $column) {
			$formColumns[$column->getId()] = $column;
		}
		$rowData = new RowDataInput();
		foreach ($data as $columnId => $value) {
			$column = $formColumns[(int)$columnId] ?? throw new BadRequestError('Column ' . $columnId . ' is not part of this form');
			if ($column->getType() === Column::TYPE_NUMBER && !self::isNumberOrEmpty($value)) {
				throw new BadRequestError('"' . $column->getTitle() . '" needs a number');
			}
			$rowData->add((int)$columnId, $value);
		}

		$this->rowService->create($tableId, null, $rowData);
	}

	private static function isNumberOrEmpty(mixed $value): bool {
		if ($value === null || $value === '') {
			return true;
		}
		return (is_int($value) || is_float($value) || is_string($value)) && is_numeric($value) && is_finite((float)$value);
	}

	/**
	 * What a visitor needs to fill the form: the page's title and description, the
	 * steps, and the form's columns with their input settings. No row, no user and
	 * no other column of the table.
	 *
	 * @return array{title: ?string, description: ?string, form: array<string, mixed>, columns: list<array<string, mixed>>}
	 * @throws NotFoundError when public forms are off, or the share is not one of a form page
	 * @throws PermissionError when the share does not allow submitting
	 * @throws BadRequestError when the form lists a column a visitor may not fill
	 * @throws Exception
	 */
	public function publicForm(Share $share): array {
		$page = $this->formPageOf($share);
		$formJson = (string)$page->getFormConfig();
		$columns = array_map(
			static fn (Column $column): array => array_intersect_key($column->jsonSerialize(), array_flip(self::PUBLIC_COLUMN_KEYS)),
			$this->publicColumns($formJson),
		);
		return [
			'title' => $page->getTitle(),
			'description' => $page->getDescription(),
			'form' => FormConfig::fromJson($formJson)->jsonSerialize(),
			'columns' => array_values($columns),
		];
	}

	/**
	 * The form page behind a link share that allows submitting. A link works only while its
	 * creator may still manage the application of the page; otherwise it is not found.
	 *
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 */
	private function formPageOf(Share $share): Page {
		if (!$this->isEnabled() || $share->getNodeType() !== self::SHARE_NODE_TYPE) {
			throw new NotFoundError('No public form for this link');
		}
		if (!$share->getPermissionCreate()) {
			throw new PermissionError('This link does not allow submitting');
		}

		try {
			$page = $this->pageMapper->findById($share->getNodeId());
		} catch (DoesNotExistException) {
			throw new NotFoundError('No public form for this link');
		}
		if ($page->getPageType() !== Page::TYPE_FORM || $page->getFormConfig() === null || $page->getNodeRelId() === null) {
			throw new NotFoundError('No public form for this link');
		}
		$sender = $share->getSender();
		if ($sender === null || $sender === '' || !$this->permissionsService->canManageContextById($page->getContextId(), $sender)) {
			throw new NotFoundError('No public form for this link');
		}
		return $page;
	}

	/**
	 * The form's columns in the order the form shows them, refused when one of them
	 * points at other rows, other places or other people: a visitor has no user to
	 * check access to a relation's rows, a link's target or the users and groups to pick.
	 * A column that needs the visitor's own files, contacts or calendars is refused when
	 * the form is shared, and left out of a form that was shared before it was added.
	 *
	 * @return list<Column>
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function publicColumns(?string $formJson, bool $sharing = false): array {
		if ($formJson === null) {
			throw new BadRequestError('The page has no form');
		}
		$columnIds = FormConfig::fromJson($formJson)->getColumnIds();
		$byId = [];
		foreach ($this->columnMapper->findAll($columnIds) as $column) {
			if (in_array($column->getType(), [Column::TYPE_RELATION, Column::TYPE_USERGROUP], true)
				|| ($column->getType() === Column::TYPE_TEXT && $column->getSubtype() === Column::SUBTYPE_TEXT_LINK)) {
				throw new BadRequestError('Column ' . $column->getId() . ' cannot be on a public form');
			}
			if (self::needsVisitorsOwnData($column)) {
				if ($sharing) {
					throw new BadRequestError('Column ' . $column->getId() . ' cannot be on a public form');
				}
				continue;
			}
			$byId[$column->getId()] = $column;
		}
		return array_values(array_filter(array_map(static fn (int $id): ?Column => $byId[$id] ?? null, $columnIds)));
	}

	/**
	 * Whether a visitor could only fill the column from their own files, contacts or
	 * calendars, which a visitor without an account does not have.
	 */
	private static function needsVisitorsOwnData(Column $column): bool {
		return $column->getType() === Column::TYPE_FILE
			|| ($column->getType() === Column::TYPE_TEXT && in_array($column->getSubtype(), [Column::SUBTYPE_TEXT_CONTACT, Column::SUBTYPE_TEXT_CALENDAR], true));
	}
}
