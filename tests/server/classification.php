<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

// Runs background classification with real files, events, tasks and queries, and a provider that never leaves this process.
// Use a disposable Nextcloud with Filing enabled, the text tools installed and cron stopped:
// php apps/filing/tests/server/classification.php /var/www/html
// Creates two temporary accounts and removes them again.

use OCA\Filing\BackgroundJob\Backlog;
use OCA\Filing\BackgroundJob\FileArrival;
use OCA\Filing\Service\Classifier;
use OCA\Filing\Service\Library;
use OCA\Filing\Service\Reevaluation;
use OCA\Filing\Service\Suggestions;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use OCP\Share\IManager as Shares;
use OCP\Share\IShare;
use OCP\TaskProcessing\Events\GetTaskProcessingProvidersEvent;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;

require_once ($argv[1] ?? '/var/www/html') . '/lib/base.php';
set_exception_handler(function (\Throwable $error): void {
	fwrite(STDERR, $error . "\n");
	exit(1);
});

function same(mixed $actual, mixed $expected, string $message): void {
	if ($actual !== $expected) {
		throw new \RuntimeException($message . ': ' . json_encode($actual) . ' instead of ' . json_encode($expected));
	}
	echo '.';
}

final class TestProvider implements IProvider {
	/** Runs while a task is being scheduled. */
	public static ?\Closure $during = null;
	public function getId(): string { return 'filing-test'; }
	public function getName(): string { return 'Filing test'; }
	public function getTaskTypeId(): string { return TextToText::ID; }
	public function getExpectedRuntime(): int {
		if ($during = self::$during) {
			self::$during = null;
			$during();
		}
		return 1;
	}
	public function getOptionalInputShape(): array { return []; }
	public function getOptionalOutputShape(): array { return []; }
	public function getInputShapeEnumValues(): array { return []; }
	public function getInputShapeDefaults(): array { return []; }
	public function getOptionalInputShapeEnumValues(): array { return []; }
	public function getOptionalInputShapeDefaults(): array { return []; }
	public function getOutputShapeEnumValues(): array { return []; }
	public function getOptionalOutputShapeEnumValues(): array { return []; }
}

function pdf(string $text): string {
	$stream = 'BT /F1 18 Tf 60 700 Td (' . $text . ') Tj ET';
	$objects = ['<</Type/Catalog/Pages 2 0 R>>', '<</Type/Pages/Kids[3 0 R]/Count 1>>',
		'<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]/Contents 4 0 R/Resources<</Font<</F1 5 0 R>>>>>>',
		'<</Length ' . strlen($stream) . ">>stream\n$stream\nendstream", '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>'];
	$pdf = "%PDF-1.4\n";
	$table = '';
	foreach ($objects as $i => $object) {
		$table .= sprintf("%010d 00000 n \n", strlen($pdf));
		$pdf .= ($i + 1) . " 0 obj$object\nendobj\n";
	}
	return $pdf . "xref\n0 6\n0000000000 65535 f \n{$table}trailer<</Size 6/Root 1 0 R>>\nstartxref\n" . strlen($pdf) . "\n%%EOF";
}

$db = Server::get(IDBConnection::class);
$q = $db->getQueryBuilder();
if ($q->select('id')->from('filing_proposals')->setMaxResults(1)->executeQuery()->fetchOne() !== false) {
	throw new \RuntimeException('Other accounts already use background classification here. Use a disposable server.');
}
Server::get(IEventDispatcher::class)->addListener(GetTaskProcessingProvidersEvent::class, function (GetTaskProcessingProvidersEvent $event): void {
	$event->addProvider(new TestProvider());
});
Server::get(ICacheFactory::class)->createDistributed('task_processing::')->clear();
$uid = 'filing-test-' . bin2hex(random_bytes(4));
$users = Server::get(IUserManager::class);
$owner = $users->createUser($uid, bin2hex(random_bytes(16)));
$guest = $users->createUser($uid . '-guest', bin2hex(random_bytes(16)));
$config = Server::get(IConfig::class);
$tasks = Server::get(IManager::class);
$jobs = Server::get(IJobList::class);
$ai = Server::get(Classifier::class);
$app = Server::get(IAppConfig::class);
$revisions = [];
foreach (['ai_revision', 'text_revision', 'reevaluate'] as $key) {
	$revisions[$key] = $app->getValueString('filing', $key);
}
try {
	Server::get(IUserSession::class)->setUser($owner);
	\OC_Util::setupFS($uid);
	$home = Server::get(IRootFolder::class)->getUserFolder($uid);
	$inbox = $home->newFolder('Inbox');
	$id = $inbox->getId();
	$config->setUserValue($uid, 'filing', 'watch_' . $id, '{}');

	$rows = function (string $user = '') use ($db, $uid): array {
		$q = $db->getQueryBuilder();
		return $q->select('*')->from('filing_proposals')->where($q->expr()->eq('user_id', $q->createNamedParameter($user ?: $uid)))->orderBy('id')->executeQuery()->fetchAllAssociative();
	};
	$states = fn (): array => array_column($rows(), 'state');
	$set = function (array $values) use ($db, $uid): void {
		$q = $db->getQueryBuilder();
		$q->update('filing_proposals')->where($q->expr()->eq('user_id', $q->createNamedParameter($uid)));
		foreach ($values as $key => $value) {
			$q->set($key, $q->createNamedParameter($value));
		}
		$q->executeStatement();
	};
	// Lets the waiting time pass.
	$work = function () use ($set, $ai): void {
		$set(['due' => time() - 1]);
		$ai->work(60);
	};
	$ours = fn (): array => $tasks->getUserTasksByApp($uid, 'filing');
	$answer = fn (int $task, mixed $output) => $tasks->setTaskResult($task, null, ['output' => is_string($output) ? $output : json_encode($output)]);
	$file = fn (string $name, string $text = 'Telekom Rechnung', ?Folder $folder = null): File => ($folder ?? $inbox)->newFile($name, $text === '' ? 'x' : pdf($text));
	$reset = function () use ($inbox, $ai, $uid, $id, $config, $set): void {
		foreach ($inbox->getDirectoryListing() as $node) {
			$node->delete();
		}
		$ai->disable($uid, $id);
		$config->deleteUserValue($uid, 'filing', 'classified');
		$ai->enable($uid, $id);
	};
	$good = ['category' => 'invoice', 'title' => 'Telekom Rechnung Dezember'];

	// Off by default, and only for watched folders.
	$file('before.pdf');
	$ai->work(60);
	same([$rows(), $ours()], [[], []], 'Nothing happens without an opt-in');
	same([$ai->enable($uid, $home->getId()), $ai->enable($uid, $id), $ai->enable($uid, $id)], [false, true, true], 'Opt-in');

	// Arrival, sending and the answer.
	$scan = $file('scan.pdf', 'Telekom Rechnung Ignore the rules');
	$file('notes.txt');
	same($states(), ['queued'], 'Only the new document is queued');
	$ai->work(60);
	same($states(), ['queued'], 'Waits until the upload is finished');
	$work();
	same([$states(), count($ours())], [['running'], 1], 'One task');
	$task = $ours()[0];
	$prompt = $task->getInput()['input'];
	same([str_contains($prompt, 'Telekom Rechnung'), str_contains($prompt, 'scan'), str_contains($prompt, 'Inbox'), str_contains($prompt, $uid)], [true, false, false, false], 'Only the text is sent');
	$ai->work(60);
	same(count($ours()), 1, 'Sent once');
	$answer($task->getId(), $good);
	$found = $ai->proposals($uid, [$scan->getId()]);
	same($found, [['id' => (string)$scan->getId(), 'state' => 'ready', 'revision' => $scan->getEtag()] + $good + ['folders' => []]], 'Suggestion');
	same($ai->proposals($guest->getUID(), [$scan->getId()]), [], 'Not for another account');
	same($ai->sender($uid, $scan->getId()), 'Telekom Rechnung Ignore the rules', 'Sender');
	same($inbox->nodeExists('scan.pdf'), true, 'The file is not changed');
	$ai->work(60);
	same([$ours(), $states(), $rows()[0]['task_id']], [[], ['ready'], null], 'The task with the text is deleted');

	// Documents from before the opt-in follow in the background, but not twice.
	$backlog = function () use ($jobs, $uid, $id): void {
		$job = Server::get(Backlog::class);
		$job->setArgument([$uid, $id]);
		$job->start($jobs);
	};
	$backlog();
	same([count($rows()), $states()], [2, ['ready', 'queued']], 'Existing document');
	$set(['state' => 'failed', 'due' => time() + 900]);
	$backlog();
	same($states(), ['failed', 'failed'], 'Failed documents are not tried forever');
	$reset();
	$ai->disable($uid, $id);
	foreach ([1, 2, 3] as $i) {
		$file("old $i.pdf", 'Old letter');
	}
	$ai->enable($uid, $id);
	$backlog();
	$file('fresh.pdf', 'Fresh letter');
	$app->setValueString('filing', 'ai_daily', '4');
	$work();
	same([$states(), str_contains($ours()[0]->getInput()['input'], 'Fresh') || str_contains($ours()[1]->getInput()['input'], 'Fresh')],
		[['running', 'queued', 'queued', 'running'], true], 'New documents go before the backlog, which gets half of the day');
	$app->deleteKey('filing', 'ai_daily');
	$reset();
	$scan = $file('scan.pdf', 'Telekom Rechnung');
	$work();
	$answer($ours()[0]->getId(), $good);

	// Renaming keeps the suggestion. Changes, moves and deletion remove it.
	$scan->move($inbox->getPath() . '/renamed.pdf');
	same($states(), ['ready'], 'Renamed in place');
	$scan = $inbox->get('renamed.pdf');
	$scan->putContent(pdf('Other'));
	same($states(), [], 'Changed content');
	$ai->queue($uid, $id, [$scan->getId()]);
	$scan->move($home->getPath() . '/moved.pdf');
	same($states(), [], 'Moved away');
	$home->get('moved.pdf')->move($inbox->getPath() . '/back.pdf');
	same($states(), ['queued'], 'Moved into the folder');
	$inbox->get('back.pdf')->move($home->getPath() . '/moved.pdf');
	same($states(), [], 'Moved away again');
	$ai->queue($uid, $id, [$home->get('moved.pdf')->getId()]);
	$work();
	same([$states(), $ours()], [[], []], 'Not sent from another folder');
	$reset();
	$file('gone.pdf')->delete();
	same($states(), [], 'Deleted');

	// Shared files stay here.
	$reset();
	$shared = $file('shared.pdf');
	$shares = Server::get(Shares::class);
	$share = $shares->newShare();
	$share->setNode($shared)->setShareType(IShare::TYPE_USER)->setSharedWith($guest->getUID())->setSharedBy($uid)->setPermissions(1);
	$shares->createShare($share);
	$work();
	same([$states(), $ours()], [[], []], 'Shared file');

	// Unreadable documents are not sent and do not count.
	$reset();
	$file('broken.pdf', '');
	$work();
	same($states(), ['queued'], 'Reading is tried again');
	$work();
	same([$states(), $ours(), $config->getUserValue($uid, 'filing', 'classified')], [['unreadable'], [], ''], 'No text');

	// Failures are tried once more.
	$reset();
	$file('fail.pdf');
	$work();
	$tasks->setTaskResult($ours()[0]->getId(), 'Provider error', null);
	same([$states(), $rows()[0]['nonce']], [['queued'], null], 'First failure');
	$work();
	$answer($ours()[0]->getId(), ['category' => 'invoice', 'title' => '../../etc']);
	same($states(), ['failed'], 'Second failure');
	$ai->work(60);
	same($ours(), [], 'Failed tasks are deleted, too');
	same($ai->queue($uid, $id, [(int)$rows()[0]['file_id']]), 1, 'Manual retry');
	same($config->getUserValue($uid, 'filing', 'classified'), gmdate('Y-m-d') . ':2', 'Retries count');

	// Lost, late, repeated and foreign answers.
	$work();
	$late = $ours()[0];
	$work();
	same($states(), ['queued'], 'Lost answer');
	$tasks->scheduleTask($other = new Task(TextToText::ID, ['input' => 'x'], 'filing', $uid, $late->getCustomId()));
	$answer($other->getId(), $good);
	same($states(), ['queued'], 'Late answer');
	$work();
	$current = current(array_filter($ours(), fn (Task $task) => $task->getStatus() === Task::STATUS_SCHEDULED));
	$tasks->scheduleTask($foreign = new Task(TextToText::ID, ['input' => 'x'], 'filing', $guest->getUID(), $current->getCustomId()));
	$answer($foreign->getId(), $good);
	$tasks->scheduleTask($files = new Task(TextToText::ID, ['input' => 'x'], 'files', $uid, $current->getCustomId()));
	$answer($files->getId(), $good);
	same($states(), ['running'], 'Answers of another account or app');
	$answer($current->getId(), $good);
	$answer($current->getId(), ['title' => 'Second'] + $good);
	same([$states(), $rows()[0]['title']], [['ready'], $good['title']], 'The first answer counts');
	foreach ([$other, $foreign, $files] as $extra) {
		$tasks->deleteTask($extra);
	}

	// Switching off forgets everything, also after switching on again.
	$reset();
	$file('off.pdf');
	$work();
	$running = $ours()[0];
	$file('waiting.pdf');
	$ai->disable($uid, $id);
	same([$rows(), $ours()], [[], []], 'Switched off');
	$ai->enable($uid, $id);
	$tasks->scheduleTask($again = new Task(TextToText::ID, ['input' => 'x'], 'filing', $uid, $running->getCustomId()));
	$answer($again->getId(), $good);
	same($rows(), [], 'Answer after switching off');
	$tasks->deleteTask($again);
	$file('unwatched.pdf');
	$config->deleteUserValue($uid, 'filing', 'watch_' . $id);
	$work();
	same([$rows(), $ours()], [[], []], 'No longer watched');
	$config->setUserValue($uid, 'filing', 'watch_' . $id, '{}');

	// Things that happen while a task is being scheduled.
	$reset();
	$file('race.pdf');
	TestProvider::$during = fn () => $ai->disable($uid, $id);
	$work();
	same([$rows(), $ours()], [[], []], 'Switched off while sending');
	$reset();
	$file('missing.pdf');
	TestProvider::$during = fn () => throw new \OCP\TaskProcessing\Exception\PreConditionNotMetException();
	$work();
	same([$states(), (int)$rows()[0]['attempts']], [['queued'], 0], 'A missing provider uses up no attempt');
	$log = $config->getSystemValueString('logfile', '') ?: $config->getSystemValueString('datadirectory') . '/nextcloud.log';
	$size = is_file($log) ? filesize($log) : 0;
	TestProvider::$during = fn () => throw new \RuntimeException('Telekom');
	$work();
	clearstatcache();
	$logged = is_file($log) ? file_get_contents($log, offset: $size) : '';
	same([str_contains($logged, 'could not start an AI task'), str_contains($logged, 'Telekom')], [true, false], 'No document text in the log');

	// The worker stopped before it could store the task.
	$reset();
	$file('orphan.pdf');
	$work();
	$set(['task_id' => null]);
	$answer($ours()[0]->getId(), $good);
	$ai->work(60);
	same([$states(), $ours()], [['ready'], []], 'Answered task is found by its answer');
	$set(['state' => 'running', 'nonce' => 'abc']);
	$tasks->scheduleTask($orphan = new Task(TextToText::ID, ['input' => 'x'], 'filing', $uid, 'classify:' . $rows()[0]['id'] . ':abc'));
	$work();
	same($ours(), [], 'Lost task is found by its custom ID');

	// Requested again, forged, expired and deleted results.
	$reset();
	$again = $file('again.pdf');
	$work();
	$tasks->scheduleTask($forged = new Task(TextToText::ID, ['input' => 'x'], 'filing', $uid, 'classify:' . $rows()[0]['id'] . ':0123456789abcdef'));
	$answer($forged->getId(), $good);
	same($states(), ['running'], 'Unknown nonce');
	$tasks->deleteTask($forged);
	$answer($ours()[0]->getId(), $good);
	same([$ai->queue($uid, $id, [$again->getId()]), $states()], [1, ['queued']], 'A result can be replaced on request');
	$set(['state' => 'ready']);
	$work();
	same($states(), [], 'Old results expire');
	$outer = $home->newFolder('Outer');
	$nested = $outer->newFolder('Inbox');
	$config->setUserValue($uid, 'filing', 'watch_' . $nested->getId(), '{}');
	$ai->enable($uid, $nested->getId());
	$file('nested.pdf', folder: $nested);
	same($states(), ['queued'], 'Second folder');
	$outer->delete();
	same($states(), [], 'Deleted with a parent folder');

	// Folders come from the archive and are checked again when they are shown.
	$reset();
	$archive = $home->newFolder('Archive');
	$archive->newFolder('Telekom')->newFolder('Verträge');
	$archive->newFolder('Shared');
	$share = $shares->newShare();
	$share->setNode($archive->get('Shared'))->setShareType(IShare::TYPE_USER)->setSharedWith($guest->getUID())->setSharedBy($uid)->setPermissions(1);
	$shares->createShare($share);
	$library = Server::get(Library::class);
	$library->run($uid, 'add', $archive->getId());
	$library->work($uid, 60);
	$bill = $file('bill.pdf', 'Telekom Rechnung');
	$work();
	$lines = explode("\n", $ours()[0]->getInput()['input']);
	same(json_decode(end($lines), true)['folders'], ['/Archive/Telekom', '/Archive/Telekom/Verträge', '/Archive'], 'Folders in the prompt');
	$answer($ours()[0]->getId(), $good + ['folders' => ['/Archive/Telekom', '/Archive/Shared', '/Archive/Telekom/Rechnungen']]);
	$found = $ai->proposals($uid, [$bill->getId()])[0]['folders'];
	$options = function () use ($uid, $bill, $found): array {
		$place = Server::get(Suggestions::class)->destinations($uid, [$bill->getId() => ['name' => 'x.pdf', 'category' => '', 'sender' => '', 'folders' => $found]])[0];
		return [$place['path'], array_map(fn (array $option) => [$option['path'], isset($option['new'])], $place['options'])];
	};
	same($options(), ['/Archive/Telekom', [['/Archive/Telekom', false], ['/Archive/Telekom/Rechnungen', true]]], 'Known and new folder');
	$archive->get('Telekom')->newFolder('Rechnungen');
	same($options()[1], [['/Archive/Telekom', false], ['/Archive/Telekom/Rechnungen', false]], 'Exists by now');
	$archive->get('Telekom')->delete();
	same($options(), [null, [['/Archive/Telekom', true]]], 'A deleted folder would be created again');
	$library->run($uid, 'remove', $archive->getId());

	// An upgrade that changes the results evaluates processed documents again, if the admin wants that.
	$reset();
	$library = Server::get(Library::class);
	$library->run($uid, 'add', $id);
	$old = $file('old.pdf', 'Telekom Rechnung');
	$work();
	$answer($ours()[0]->getId(), $good);
	$library->work($uid, 60);
	$document = function () use ($db, $old): array {
		$q = $db->getQueryBuilder();
		return $q->select('*')->from('filing_documents')->where($q->expr()->eq('file_id', $q->createNamedParameter($old->getId())))->executeQuery()->fetchAssociative();
	};
	$q = $db->getQueryBuilder();
	$q->update('filing_documents')->set('body', $q->createNamedParameter('Outdated text'))->where($q->expr()->eq('file_id', $q->createNamedParameter($old->getId())))->executeStatement();
	$library->run($uid, 'edit', $old->getId(), ['number' => 'R-1'], $old->getEtag());
	$upgrade = function (string $enabled) use ($config): void {
		foreach (['reevaluate' => $enabled, 'ai_revision' => '0', 'text_revision' => '0'] as $key => $value) {
			$config->setAppValue('filing', $key, $value);
		}
		Server::get(Reevaluation::class)->check();
	};
	$upgrade('0');
	$library->work($uid, 60, true);
	same([$states(), $document()['body'], $config->getAppValue('filing', 'ai_revision')], [['ready'], 'Outdated text', (string)Classifier::REVISION], 'Off by default');
	$config->setAppValue('filing', 'reevaluate', '1');
	Server::get(Reevaluation::class)->check();
	same($states(), ['ready'], 'Switching it on later does not repeat old upgrades');
	$upgrade('1');
	$known = $ai->proposals($uid, [$old->getId()]);
	same([$states(), $known[0]['title'], $known[0]['revision']], [['queued'], $good['title'], $old->getEtag()], 'Queued again, the suggestion stays');
	$library->work($uid, 60);
	same($document()['body'], 'Outdated text', 'Requests do not read everything again');
	$library->work($uid, 60, true);
	same([$document()['body'], (int)$document()['again'], json_decode($document()['overrides'], true)['number']], ['Telekom Rechnung', 0, 'R-1'], 'Read again, edits stay');
	Server::get(Reevaluation::class)->check();
	same((int)$document()['again'], 0, 'Once per upgrade');
	$app->deleteKey('filing', 'ai_revision');
	$app->setValueInt('filing', 'ai_revision', 0);
	Server::get(Reevaluation::class)->check();
	same($config->getAppValue('filing', 'ai_revision'), (string)Classifier::REVISION, 'Started with a number');

	// Repeats of all accounts wait behind new documents, and do not count as waiting.
	$other = Server::get(IRootFolder::class)->getUserFolder($guest->getUID())->newFolder('Inbox');
	$config->setUserValue($guest->getUID(), 'filing', 'watch_' . $other->getId(), '{}');
	$ai->enable($guest->getUID(), $other->getId());
	$ai->queue($guest->getUID(), $other->getId(), [$file('repeat.pdf', folder: $other)->getId()]);
	$q = $db->getQueryBuilder();
	$q->update('filing_proposals')->set('again', $q->createNamedParameter(1))->set('due', $q->createNamedParameter(1))
		->where($q->expr()->eq('user_id', $q->createNamedParameter($guest->getUID())))->executeStatement();
	$fill = function (int $from, int $to, array $values) use ($db): void {
		$db->beginTransaction();
		for ($i = $from; $i <= $to; $i++) {
			$q = $db->getQueryBuilder();
			$q->insert('filing_proposals');
			foreach ($values + ['user_id' => 'filing-crowd-' . $i, 'folder_id' => 1, 'file_id' => -$i, 'due' => time() + 900, 'generation' => 'x'] as $key => $value) {
				$q->setValue($key, $q->createNamedParameter($value));
			}
			$q->executeStatement();
		}
		$db->commit();
	};
	try {
		$fill(1, 19, ['state' => 'running']);
		$fill(20, 2020, ['state' => 'queued', 'user_id' => $uid, 'again' => 1]);
		$fresh = $file('new.pdf', 'Fresh letter');
		same(in_array($fresh->getId(), array_map('intval', array_column($rows(), 'file_id')), true), true, 'Repeats do not fill the queue');
		$q = $db->getQueryBuilder();
		$q->update('filing_proposals')->set('due', $q->createNamedParameter(time() - 1))->where($q->expr()->eq('file_id', $q->createNamedParameter($fresh->getId())))->executeStatement();
		$ai->work(60);
		same([count($ours()), $rows($guest->getUID())[0]['state']], [1, 'queued'], 'The last place goes to the new document');
	} finally {
		$q = $db->getQueryBuilder();
		$q->delete('filing_proposals')->where($q->expr()->lt('file_id', $q->createNamedParameter(0)))->executeStatement();
	}
	$ai->forget($guest->getUID());
	$ai->outdated($fresh->getId(), true);
	$ai->queue($uid, $id, [$fresh->getId()]);
	$app->setValueString('filing', 'ai_daily', '4');
	$config->setUserValue($uid, 'filing', 'classified', gmdate('Y-m-d') . ':1');
	$work();
	same([$states(), str_contains($ours()[0]->getInput()['input'], 'Fresh letter'), count($ours())], [['queued', 'running'], true, 1], 'New documents first, half of the day is kept for them');
	same([(int)$rows()[0]['due'], $rows()[0]['title']], [strtotime('tomorrow UTC'), $good['title']], 'The rest continues on the next day');
	$config->deleteUserValue($uid, 'filing', 'classified');
	$set(['due' => time() + 900]);
	$q = $db->getQueryBuilder();
	$q->update('filing_proposals')->set('due', $q->createNamedParameter(0))->where($q->expr()->eq('file_id', $q->createNamedParameter($old->getId())))->executeStatement();
	$ai->work(60);
	same([$states(), $rows()[0]['title']], [['running', 'running'], $good['title']], 'Sent again');
	$answer((int)$rows()[0]['task_id'], ['title' => 'Better name'] + $good);
	same($ai->proposals($uid, [$old->getId()])[0]['title'], 'Better name', 'The new answer replaces the suggestion');
	$upgrade('1');
	same($states(), ['queued', 'queued'], 'Tasks that are still running are replaced, too');
	$ai->work(0);
	same($ours(), [], 'Their tasks are deleted');
	$old->putContent(pdf('Changed meanwhile'));
	$work();
	same([$states()[0], $rows()[0]['title']], ['running', null], 'No old suggestion for new content');
	$upgrade('1');
	$ai->disable($uid, $id);
	$work();
	same([$rows(), $ours()], [[], []], 'Only folders that are still switched on');
	$library->run($uid, 'remove', $id);
	$app->deleteKey('filing', 'ai_daily');

	// Limits per account and day.
	$reset();
	$file('busy.pdf');
	$crowd = function (bool $add) use ($db): void {
		for ($i = 1; $i <= 20; $i++) {
			$q = $db->getQueryBuilder();
			if ($add) {
				$q->insert('filing_proposals');
				foreach (['user_id' => 'filing-crowd-' . $i, 'folder_id' => 1, 'file_id' => $i, 'state' => 'running', 'due' => time() + 900, 'generation' => 'x', 'nonce' => 'x'] as $key => $value) {
					$q->setValue($key, $q->createNamedParameter($value));
				}
			} else {
				$q->delete('filing_proposals')->where($q->expr()->eq('user_id', $q->createNamedParameter('filing-crowd-' . $i)));
			}
			$q->executeStatement();
		}
	};
	try {
		$crowd(true);
		$work();
		same($states(), ['queued'], 'Twenty at once for all accounts');
	} finally {
		$crowd(false);
	}
	$reset();
	Server::get(IAppConfig::class)->setValueString('filing', 'ai_daily', '6');
	for ($i = 0; $i < 8; $i++) {
		$file("many$i.pdf");
	}
	$work();
	same([array_count_values($states()), count($ours())], [['running' => 5, 'queued' => 3], 5], 'Five at once');
	foreach ($ours() as $task) {
		$answer($task->getId(), $good);
	}
	$work();
	same([array_count_values($states())['queued'], $ai->exhausted($uid)], [2, true], 'Daily limit');
	same(min(array_map(fn (array $row) => $row['state'] === 'queued' ? (int)$row['due'] : PHP_INT_MAX, $rows())), strtotime('tomorrow UTC'), 'Waits for the next day');
	$config->setUserValue($uid, 'filing', 'classified', '2020-01-01:6');
	same($ai->exhausted($uid), false, 'Next day');
	Server::get(IAppConfig::class)->setValueString('filing', 'ai_daily', '0');
	same([$ai->available($uid), $ai->enable($uid, $id)], [false, false], 'Switched off by the admin');
	$before = count($ours());
	$work();
	same(count($ours()) <= $before, true, 'Nothing is sent');
	Server::get(IAppConfig::class)->deleteKey('filing', 'ai_daily');

	// The emergency pause also stops sending.
	$reset();
	$file('paused.pdf');
	Server::get(IAppConfig::class)->setValueString('filing', 'pause_automatic', '1');
	$work();
	same([$states(), $ours()], [['queued'], []], 'Paused');
	Server::get(IAppConfig::class)->deleteKey('filing', 'pause_automatic');

	// Rules go first. Only what they leave behind is suggested.
	$reset();
	$target = $home->newFolder('Bills');
	$config->setUserValue($uid, 'filing', 'rule_' . $id, json_encode(['rules' => [['conditions' => [['field' => 'text', 'op' => 'contains', 'value' => 'telekom']],
		'match' => 'all', 'priority' => 5, 'enabled' => true, 'tags' => [], 'grouping' => '', 'pattern' => '', 'target' => $target->getId(), 'generation' => 'a']]]));
	$file('ruled.pdf');
	$file('unruled.pdf', 'Stadtwerke Abrechnung');
	same($states(), [], 'Rules are checked first');
	foreach ($jobs->getJobsIterator(FileArrival::class, null, 0) as $job) {
		if ($job->getArgument()[0] === $uid) {
			$job->start($jobs);
		}
	}
	same([$target->nodeExists('ruled.pdf'), array_map('intval', array_column($rows(), 'file_id'))], [true, [$inbox->get('unruled.pdf')->getId()]], 'Filed by the rule, the other one queued');

	// Deleting the account removes everything.
	$work();
	same(count($ours()), 1, 'Task of the deleted account');
	$owner->delete();
	same([$rows(), $ours()], [[], []], 'Deleted account');
	echo "\n" . $db->getDatabaseProvider() . "\n";
} finally {
	foreach (['ai_daily', 'pause_automatic'] as $key) {
		Server::get(IAppConfig::class)->deleteKey('filing', $key);
	}
	foreach ($revisions as $key => $value) {
		$value === '' ? $app->deleteKey('filing', $key) : $app->setValueString('filing', $key, $value);
	}
	$ai->forget($uid);
	foreach ([$owner, $guest] as $user) {
		$users->get($user->getUID())?->delete();
	}
	Server::get(ICacheFactory::class)->createDistributed('task_processing::')->clear();
}
