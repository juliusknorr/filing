<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Controller;

use OCA\Filing\BackgroundJob\Monitor;
use OCA\Filing\Service\Classifier;
use OCA\Filing\Service\Extractor;
use OCA\Filing\Service\Filer;
use OCA\Filing\Service\Journal;
use OCA\Filing\Service\Naming;
use OCA\Filing\Service\Rule;
use OCA\Filing\Service\Tags;
use OCA\Filing\Service\MailStatus;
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
	public function __construct(IRequest $request, private string $userId, private IRootFolder $root, private IConfig $config, private MailStatus $mailStatus, private IJobList $jobs, private IDBConnection $db, private Filer $filer, private Tags $tags, private Extractor $extractor, private Journal $journal, private Classifier $classifier) {
		parent::__construct('filing', $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/inspect')]
	public function inspect(int $fileId, string $revision): JSONResponse {
		$file = $this->root->getUserFolder($this->userId)->getFirstNodeById($fileId);
		if (!$file instanceof File || !$file->isReadable() || $file->getOwner()?->getUID() !== $this->userId
			|| $file->getEtag() !== $revision || !preg_match('/\.(pdf|png|jpe?g)$/iD', $file->getName())) {
			return new JSONResponse([], 409);
		}
		$digest = null;
		if ($file->getSize() > 0 && $file->getSize() <= 33554432 && ($stream = $file->fopen('r'))) {
			try {
				$hash = hash_init('sha256');
				if (hash_update_stream($hash, $stream, 33554433) === $file->getSize()) {
					$digest = hash_final($hash);
				}
			} finally {
				fclose($stream);
			}
		}
		$result = $this->extractor->read($file, true);
		$text = $result['text'] ?? '';
		$response = new JSONResponse(Naming::fields($text) + [
			'thumbnail' => $result['thumbnail'] ?? null,
			'text' => $text, 'digest' => $digest, 'tags' => $this->tags->visible($this->userId, $fileId),
		]);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/simulate')]
	public function simulate(int $folderId, int $fileId, string $revision, string $approval = ''): JSONResponse {
		return new JSONResponse($this->filer->process($this->userId, $folderId, $fileId, $revision, null, $approval));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/watches')]
	public function watches(): JSONResponse {
		$compatible = \OCA\Filing\Service\MailAdapter::compatible();
		$failures = $this->mailStatus->failures($this->userId);
		$status = $this->classifier->status($this->userId);
		$limit = ['daily' => $this->classifier->daily(), 'exhausted' => $this->classifier->exhausted($this->userId)];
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
			$rules = [];
			foreach (Rule::rules($this->config->getUserValue($this->userId, 'filing', 'rule_' . $id)) as $rule) {
				$rule = ['conditions' => Rule::conditions($rule)] + $rule + ['match' => 'all', 'priority' => Rule::PRIORITY, 'enabled' => true];
				$target = $home->getFirstNodeById($rule['target']);
				$rule['destination'] = $target instanceof Folder && $target->isReadable() ? $home->getRelativePath($target->getPath()) : null;
				$rule['labels'] = $this->tags->labels($this->userId, $rule['tags'] ?? []);
				$rules[] = $rule;
			}
			$result[] = [
				'mailUnavailable' => !$compatible && $this->config->getUserValue($this->userId, 'filing', 'mail_' . $id) !== '',
				'mailFailure' => isset($failures[$id]) ? (in_array('failed', $failures[$id], true) ? 'failed' : 'retrying') : null,
				'mailSkipped' => $this->mailStatus->skipped($this->userId, $id),
				'rules' => $rules,
				'ai' => $this->config->getUserValue($this->userId, 'filing', 'ai_' . $id) === '' ? null : (object)($status[$id] ?? []),
				'aiLimit' => $limit,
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
			$this->mailStatus->stop($this->userId, $id);
			$this->classifier->disable($this->userId, $id);
			$this->config->deleteUserValue($this->userId, 'filing', 'rule_' . $id);
			$this->config->deleteUserValue($this->userId, 'filing', $key);
			$this->jobs->remove(Monitor::class, $args);
			return new JSONResponse([]);
		}
		$folder = $this->root->getUserFolder($this->userId)->getFirstNodeById($id);
		if (!$folder instanceof Folder || !$folder->isReadable()) {
			return new JSONResponse([], 404);
		}
		$previous = $this->config->getUserValue($this->userId, 'filing', $key);
		if ($action === 'add' && !$previous && count(array_filter($this->config->getUserKeys($this->userId, 'filing'), fn ($k) => str_starts_with($k, 'watch_'))) >= 20) {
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
			->andWhere($q->expr()->eq('phase', $q->createNamedParameter('done')))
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
	#[\OCP\AppFramework\Http\Attribute\UserRateLimit(limit: 10, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/extract')]
	public function extract(int $fileId, string $revision): JSONResponse {
		$file = $this->root->getUserFolder($this->userId)->getFirstNodeById($fileId);
		if (!$file instanceof File || $file->getOwner()?->getUID() !== $this->userId
			|| $file->getEtag() !== $revision || !$this->config->getUserValue($this->userId, 'filing', 'watch_' . $file->getParent()->getId())) {
			return new JSONResponse([], 409);
		}
		$result = $this->extractor->read($file);
		return $result ? new JSONResponse($result + ['fields' => Naming::fields($result['text'])]) : new JSONResponse([], 422);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/rule')]
	public function rule(int $id, mixed $conditions = [], mixed $match = 'all', mixed $priority = Rule::PRIORITY, int $target = 0, string $remove = '', string $pattern = '', string $grouping = '', array $tags = [], string $replace = ''): JSONResponse {
		$key = 'rule_' . $id;
		$raw = $this->config->getUserValue($this->userId, 'filing', $key);
		$rules = Rule::rules($raw);
		$index = count($rules);
		if ($replace !== '' || $remove !== '') {
			$index = array_search($remove ?: $replace, array_column($rules, 'generation'), true);
			if ($index === false || ($remove !== '' && $replace !== '')) {
				return new JSONResponse([], 409);
			}
			$enabled = $rules[$index]['enabled'] ?? true;
			unset($rules[$index]);
		}
		if ($remove !== '') {
			$rules = array_values($rules);
			$this->config->setUserValue($this->userId, 'filing', $key, json_encode(['rules' => $rules], JSON_THROW_ON_ERROR), $raw);
			return new JSONResponse([]);
		}
		$matching = Rule::validate($conditions, $match, $priority);
		$content = $matching !== null && in_array('text', array_column($matching['conditions'], 'field'), true);
		if ($matching === null || count($rules) >= 10 || $this->tags->labels($this->userId, $tags) === null
			|| ($grouping !== '' && (!$content || !in_array($grouping, ['year', 'month'], true)))
			|| ($pattern !== '' && (!$content || !Naming::valid($pattern)))) {
			return new JSONResponse([], 400);
		}
		$home = $this->root->getUserFolder($this->userId);
		$dest = $home->getFirstNodeById($target);
		$source = $home->getFirstNodeById($id);
		if (!$source instanceof Folder || !$dest instanceof Folder || !$dest->isCreatable()
			|| !$this->config->getUserValue($this->userId, 'filing', 'watch_' . $id)
			|| $this->config->getUserValue($this->userId, 'filing', 'watch_' . $target)
			|| $source->getOwner()?->getUID() !== $this->userId
			|| $dest->getOwner()?->getUID() !== $this->userId) {
			return new JSONResponse([], 409);
		}
		foreach ($rules as $existing) {
			if (Rule::conditions($existing) === $matching['conditions'] && ($existing['match'] ?? 'all') === $matching['match']) {
				return new JSONResponse([], 409);
			}
		}
		$rules[$index] = $matching + ['enabled' => $enabled ?? true, 'tags' => $tags, 'grouping' => $grouping, 'pattern' => $pattern, 'target' => $target, 'generation' => bin2hex(random_bytes(16))];
		ksort($rules);
		$this->config->setUserValue($this->userId, 'filing', $key, json_encode(['rules' => $rules], JSON_THROW_ON_ERROR), $raw ?: null);
		return new JSONResponse([]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/toggle')]
	public function toggle(int $id, string $generation, mixed $enabled): JSONResponse {
		if (!is_bool($enabled)) {
			return new JSONResponse([], 400);
		}
		$key = 'rule_' . $id;
		$raw = $this->config->getUserValue($this->userId, 'filing', $key);
		$rules = Rule::rules($raw);
		$index = array_search($generation, array_column($rules, 'generation'), true);
		if ($index === false) {
			return new JSONResponse([], 409);
		}
		// A new generation rejects edits opened before the switch.
		$rules[$index] = ['enabled' => $enabled, 'generation' => bin2hex(random_bytes(16))] + $rules[$index];
		$this->config->setUserValue($this->userId, 'filing', $key, json_encode(['rules' => $rules], JSON_THROW_ON_ERROR), $raw);
		return new JSONResponse([]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/prepare')]
	public function prepare(int $fileId, string $source, string $target, string $revision, int $reverses = 0): JSONResponse {
		$home = $this->root->getUserFolder($this->userId);
		$file = $home->getFirstNodeById($fileId);
		if (!$file instanceof File || !$file->isReadable() || $file->getEtag() !== $revision
			|| ltrim($home->getRelativePath($file->getPath()), '/') !== $source
			|| $source === $target || preg_match('~(^|/)(\.\.?|)(/|$)~', $target) || strlen($target) > 4096
			|| $home->nodeExists($target)) {
			return new JSONResponse([], 409);
		}
		return new JSONResponse(['id' => $this->journal->begin($this->userId, $file, $source, $target, $reverses, false)]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/finish')]
	public function finish(int $id): JSONResponse {
		return new JSONResponse([], $this->journal->finish($this->userId, $id) ? 200 : 409);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/recover')]
	public function recover(): JSONResponse {
		$this->journal->recover($this->userId);
		return new JSONResponse([]);
	}
}
