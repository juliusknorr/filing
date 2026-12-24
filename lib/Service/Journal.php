<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

final class Journal {
	public function __construct(private IDBConnection $db, private IRootFolder $root, private LoggerInterface $logger) {
	}

	public function begin(string $uid, File $file, string $source, string $target, int $reverses, bool $auto): int {
		$q = $this->db->getQueryBuilder();
		$q->insert('filing_history');
		foreach (['user_id' => $uid, 'file_id' => $file->getId(), 'source_path' => $source,
			'target_path' => $target, 'revision' => $file->getEtag(), 'reverses' => $reverses,
			'phase' => 'pending', 'automatic' => (int)$auto, 'created_at' => time()] as $key => $value) {
			$q->setValue($key, $q->createNamedParameter($value));
		}
		$q->executeStatement();
		return $q->getLastInsertId();
	}

	// Reconciliation never repeats a move. Only an exact target identity proves completion.
	public function finish(string $uid, int $id, bool $expired = false): bool {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('filing_history')
			->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($id)));
		$item = $q->executeQuery()->fetchAssociative();
		if (!$item || $item['phase'] !== 'pending') {
			return ($item['phase'] ?? '') === 'done';
		}
		$home = $this->root->getUserFolder($uid);
		try {
			$file = $home->get($item['target_path']);
			$matched = $file instanceof File && $file->isReadable()
				&& $file->getId() === (int)$item['file_id'] && $file->getEtag() === $item['revision'];
		} catch (NotFoundException) {
			$matched = false;
		}
		if (!$matched && !$expired) {
			return false;
		}
		$q = $this->db->getQueryBuilder();
		$q->update('filing_history')->set('phase', $q->createNamedParameter($matched ? 'done' : 'unverified'))
			->where($q->expr()->eq('id', $q->createNamedParameter($id)))
			->andWhere($q->expr()->eq('phase', $q->createNamedParameter('pending')))
			->executeStatement();
		return $matched;
	}

	public function forget(string $uid): void {
		$q = $this->db->getQueryBuilder();
		$q->delete('filing_history')->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)))->executeStatement();
	}

	public function recover(?string $uid = null): void {
		$q = $this->db->getQueryBuilder();
		$q->select('id', 'user_id', 'created_at')->from('filing_history')
			->where($q->expr()->eq('phase', $q->createNamedParameter('pending')))
			->orderBy('created_at', 'ASC')->setMaxResults(50);
		if ($uid !== null) {
			$q->andWhere($q->expr()->eq('user_id', $q->createNamedParameter($uid)));
		}
		foreach ($q->executeQuery()->fetchAllAssociative() as $item) {
			try {
				$this->finish($item['user_id'], (int)$item['id'], (int)$item['created_at'] < time() - 600);
			} catch (\Exception $error) {
				$this->logger->warning('Filing could not verify an operation', ['id' => $item['id'], 'exception' => $error]);
			}
		}
	}
}
