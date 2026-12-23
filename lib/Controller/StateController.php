<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Controller;

use OCA\Filing\BackgroundJob\Monitor;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;

final class StateController extends Controller {
	public function __construct(IRequest $request, private string $userId, private IRootFolder $root, private IConfig $config, private IJobList $jobs, private IDBConnection $db) {
		parent::__construct('filing', $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/watches')]
	public function watches(): JSONResponse {
		$home = $this->root->getUserFolder($this->userId);
		$result = [];
		foreach ($this->config->getUserKeys($this->userId, 'filing') as $key) {
			if (!str_starts_with($key, 'watch_')) {
				continue;
			}
			$id = (int)substr($key, 6);
			$folder = $home->getFirstNodeById($id);
			$watch = json_decode($this->config->getUserValue($this->userId, 'filing', $key), true);
			if (!$watch) {
				continue;
			}
			$visible = $folder instanceof Folder && $folder->isReadable();
			$result[] = [
				'id' => $id,
				'path' => $visible ? '/' . trim($home->getRelativePath($folder->getPath()), '/') : null,
				'etag' => $visible ? $folder->getEtag() : null,
				'changed' => $watch['seen'] !== $watch['checked'] || ($visible && $watch['seen'] !== $folder->getEtag()),
			];
		}
		return new JSONResponse($result);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/watch')]
	public function watch(int $id, string $action, string $etag = ''): JSONResponse {
		$key = 'watch_' . $id;
		$args = [$this->userId, $id];
		if ($action === 'remove') {
			$this->config->deleteUserValue($this->userId, 'filing', $key);
			$this->jobs->remove(Monitor::class, $args);
			return new JSONResponse([]);
		}
		$folder = $this->root->getUserFolder($this->userId)->getFirstNodeById($id);
		if (!$folder instanceof Folder || !$folder->isReadable()) {
			return new JSONResponse([], 404);
		}
		$previous = $this->config->getUserValue($this->userId, 'filing', $key);
		if ($action === 'add' && !$previous && count($this->config->getUserKeys($this->userId, 'filing')) >= 20) {
			return new JSONResponse([], 409);
		}
		if ($action !== 'add' && ($action !== 'seen' || !$previous || $folder->getEtag() !== $etag)) {
			return new JSONResponse([], 409);
		}
		$value = json_encode(['seen' => $folder->getEtag(), 'checked' => $folder->getEtag()], JSON_THROW_ON_ERROR);
		$this->config->setUserValue($this->userId, 'filing', $key, $value, $previous ?: null);
		if ($action === 'add') {
			$this->jobs->add(Monitor::class, $args);
		}
		return new JSONResponse([]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/history')]
	public function history(int $before = 0): JSONResponse {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('filing_history')
			->where($q->expr()->eq('user_id', $q->createNamedParameter($this->userId)))
			->orderBy('id', 'DESC')->setMaxResults(50);
		if ($before > 0) {
			$q->andWhere($q->expr()->lt('id', $q->createNamedParameter($before)));
		}
		return new JSONResponse($q->executeQuery()->fetchAll());
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/latest')]
	public function latest(array $ids): JSONResponse {
		if (!$ids || count($ids) > 250) {
			return new JSONResponse([], 400);
		}
		$q = $this->db->getQueryBuilder();
		$q->selectAlias($q->func()->max('id'), 'latest')->from('filing_history')
			->where($q->expr()->eq('user_id', $q->createNamedParameter($this->userId)))
			->andWhere($q->expr()->in('file_id', $q->createNamedParameter(array_map('intval', $ids), IQueryBuilder::PARAM_INT_ARRAY)))
			->groupBy('file_id');
		$keys = $q->executeQuery()->fetchFirstColumn();
		if (!$keys) {
			return new JSONResponse([]);
		}
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('filing_history')
			->where($q->expr()->eq('user_id', $q->createNamedParameter($this->userId)))
			->andWhere($q->expr()->in('id', $q->createNamedParameter($keys, IQueryBuilder::PARAM_INT_ARRAY)));
		return new JSONResponse($q->executeQuery()->fetchAll());
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/history')]
	public function record(int $fileId, string $source, string $target, string $revision, int $reverses = 0): JSONResponse {
		$home = $this->root->getUserFolder($this->userId);
		$file = $home->getFirstNodeById($fileId);
		if (!$file instanceof File || !$file->isReadable() || $file->getEtag() !== $revision
			|| ltrim($home->getRelativePath($file->getPath()), '/') !== $target
			|| $source === $target || preg_match('~(^|/)(\\.\\.?|)(/|$)~', $source) || strlen($source) > 4096) {
			return new JSONResponse([], 409);
		}
		$q = $this->db->getQueryBuilder();
		$q->insert('filing_history');
		foreach (['user_id' => $this->userId, 'file_id' => $fileId, 'source_path' => $source,
			'target_path' => $target, 'revision' => $revision, 'reverses' => $reverses, 'created_at' => time()] as $key => $value) {
			$q->setValue($key, $q->createNamedParameter($value));
		}
		$q->executeStatement();
		return new JSONResponse(['id' => $q->getLastInsertId()]);
	}
}
