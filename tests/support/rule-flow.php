<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

// Runs the arrival, filing and rule endpoints against stubs. Included by tests/rules.php.

namespace OCP\EventDispatcher;
class Event {}
interface IEventListener {}

namespace OCP\Files;
class Node {
	public function __construct(public int $id = 0, public string $path = '', public ?Folder $parent = null) {}
	public function getId() { return $this->id; }
	public function getPath() { return $this->path; }
	public function getName() { return basename($this->path); }
	public function getParent() { return $this->parent; }
	public function getEtag() { return 'etag'; }
	public function getOwner() { return $this; }
	public function getUID() { return 'alice'; }
	public function getMountPoint() { static $mount; return $mount ??= new Node(); }
	public function isReadable() { return true; }
	public function isCreatable() { return true; }
	public function isDeletable() { return true; }
}
class File extends Node {}
class Folder extends Node {
	public array $nodes = [];
	public function getFirstNodeById($id) { return $this->nodes[$id] ?? null; }
	public function getRelativePath($path) { return $path; }
	public function nodeExists($name) { return false; }
}
class IRootFolder extends Folder {
	public function getUserFolder($uid) { return $this; }
}

namespace OCP\Files\Events\Node;
class NodeCreatedEvent extends \OCP\EventDispatcher\Event {
	public function __construct(private $node) {}
	public function getNode() { return $this->node; }
}

namespace OCP\Lock;
interface ILockingProvider {}

namespace OCP\Share;
class IManager {
	public function getAccessList($node) { return ['users' => ['alice']]; }
}

namespace OCP\SystemTag;
class ISystemTagObjectMapper {}

namespace OCP\BackgroundJob;
class IJobList {
	public array $queued = [];
	public function add($class, $args) { $this->queued[] = $args; }
}

namespace Psr\Log;
class LoggerInterface {
	public function warning($text, $context) { throw $context['exception']; }
}

namespace OCP\AppFramework;
class Controller {
	public function __construct($app, $request) {}
}

namespace OCP\AppFramework\Http;
class JSONResponse {
	public function __construct(public $data, public int $status = 200) {}
}

namespace OCP;
class IRequest {}
class IDBConnection {}
class IUserSession {
	public function getUser() { return new Files\Node(); }
}
class IConfig {
	public array $values = ['watch_1' => '{"seen":"etag","checked":"etag"}'];
	public function getUserValue($uid, $app, $key) { return $this->values[$key] ?? ''; }
	public function setUserValue($uid, $app, $key, $value, $previous = null) {
		if ($previous !== null && $previous !== $this->values[$key]) {
			throw new \RuntimeException('Precondition failed');
		}
		$this->values[$key] = $value;
	}
	public function getUserKeys($uid, $app) { return array_keys($this->values); }
	public function getAppValue($app, $key, $default) { return $default; }
	public function getSystemValueBool($key, $default) { return $default; }
}

namespace OCA\Filing\Service;
class Classifier {
	public array $arrived = [];
	public function arrived($uid, $file) { $this->arrived[] = $file->getName(); }
	public function status($uid) { return []; }
	public function daily() { return 50; }
	public function exhausted($uid) { return false; }
	public function disable($uid, $id) {}
}
class Tags {
	public function labels($uid, $tags) { return []; }
}
class Journal {}
class MailStatus {
	public function skipped($uid, $id) { return []; }
	public function failures($uid) { return []; }
}
class MailAdapter {
	public static function compatible() { return true; }
}
class Extractor {
	public int $calls = 0;
	public ?string $text = null;
	public bool $complete = true;
	public function read($file) {
		$this->calls++;
		return $this->text === null ? null : ['text' => $this->text, 'ocr' => false, 'complete' => $this->complete];
	}
}

require __DIR__ . '/../../lib/Service/Filer.php';
require __DIR__ . '/../../lib/Listener/Arrival.php';
require __DIR__ . '/../../lib/Controller/StateController.php';

function same(mixed $actual, mixed $expected, string $title): void {
	if ($actual !== $expected) {
		throw new \RuntimeException($title . ': ' . json_encode($actual) . ' instead of ' . json_encode($expected));
	}
}

$home = new \OCP\Files\IRootFolder(0, '');
$inbox = new \OCP\Files\Folder(1, '/Scans', $home);
$file = new \OCP\Files\File(3, '/Scans/Telekom_May.pdf', $inbox);
$home->nodes = [1 => $inbox, 2 => new \OCP\Files\Folder(2, '/Telekom', $home), 3 => $file];
$config = new \OCP\IConfig();
$jobs = new \OCP\BackgroundJob\IJobList();
$extractor = new Extractor();
$filer = new Filer($home, $config, new \OCP\Share\IManager(), new \OCP\SystemTag\ISystemTagObjectMapper(), new Tags(), $extractor, new Journal(), new class implements \OCP\Lock\ILockingProvider {});
$arrival = new \OCA\Filing\Listener\Arrival($config, new \OCP\IUserSession(), $jobs, new \Psr\Log\LoggerInterface(), $classifier = new Classifier());
$controller = new \OCA\Filing\Controller\StateController(new \OCP\IRequest(), 'alice', $home, $config, new MailStatus(), new \OCP\IDBConnection(), $filer, new Tags(), $extractor, new Journal(), $classifier);

$store = function (array ...$rules) use ($config): string {
	return $config->values['rule_1'] = json_encode(['rules' => $rules]);
};
$stored = fn (): array => json_decode($config->values['rule_1'], true)['rules'];
$preview = fn (?string $generation = null): array => $filer->process('alice', 1, 3, 'etag', $generation, '');
$queued = function () use ($arrival, $jobs, $file): int {
	$jobs->queued = [];
	$arrival->handle(new \OCP\Files\Events\Node\NodeCreatedEvent($file));
	return count($jobs->queued);
};

$old = ['tags' => [], 'grouping' => '', 'pattern' => '', 'content' => false, 'prefix' => 'Telekom', 'words' => [], 'target' => 2, 'generation' => 'old'];
$oldText = ['content' => true, 'prefix' => '', 'words' => ['mahnung', 'telekom'], 'generation' => 'text'] + $old;
$reminder = ['conditions' => [['field' => 'name', 'op' => 'contains', 'value' => 'telekom'], ['field' => 'text', 'op' => 'excludes', 'value' => 'mahnung']],
	'match' => 'all', 'priority' => 6, 'enabled' => true, 'target' => 2, 'generation' => 'new'];

// Rules in the 0.13.1 format.
$raw = $store($old);
same($queued(), 1, 'Old rule queues a job');
same($classifier->arrived, [], 'A document for a rule is not suggested by AI on arrival');
same($jobs->queued[0], ['alice', 1, 3, 'etag', hash('sha256', $raw)], 'Job carries the configuration hash');
same($preview(hash('sha256', $raw))['path'], '/Telekom/Telekom_May.pdf', 'Old rule files the document');
same($extractor->calls, 0, 'Old file name rule does not extract text');
same($preview('stale')['status'], 'blocked', 'Stale job is rejected');
$store($oldText);
same($preview()['status'], 'unreadable', 'Old text rule without text');
$extractor->text = "Telekom\nMahnung";
same($preview()['status'], 'ready', 'Old text rule with text');

// Without a possible rule the document goes to the classification, which checks the opt-in.
$store(['prefix' => 'Vodafone'] + $old);
same([$queued(), $classifier->arrived], [0, ['Telekom_May.pdf']], 'No rule');

// Missing text, priority and disabled rules.
$extractor->text = null;
$store($reminder, $old);
same($preview()['status'], 'unreadable', 'Unknown exclusion must not fall back to a lower priority');
$extractor->text = 'Rechnung';
same($preview()['conditions'], $reminder['conditions'], 'Exclusion satisfied');
$extractor->text = 'Mahnung';
same($preview()['conditions'], [['field' => 'name', 'op' => 'starts', 'value' => 'Telekom']], 'Excluded document uses the next priority');
$extractor->calls = 0;
$store(['enabled' => false] + $reminder);
same($queued(), 0, 'Disabled rule does not queue a job');
same($preview()['status'], 'unmatched', 'Disabled rule does not match');
$store(['priority' => 4] + $reminder, $old);
same($preview()['status'], 'ready', 'Higher priority file name rule wins');
same($extractor->calls, 0, 'Text is not extracted without need');
$extractor->text = 'Rechnung';
$extractor->complete = false;
$store($reminder, $old);
same($preview()['status'], 'unreadable', 'An excluded word could be on a page without text');
same($controller->extract(3, 'etag')->status, 422, 'A rule needs the whole text');
$extractor->complete = true;
same($preview()['status'], 'ready', 'Whole text');
same($controller->extract(3, 'etag')->status, 200, 'Whole text in the editor');

// Endpoints keep untouched rules as they are and reject stale or invalid edits.
$store($old);
$names = [['field' => 'name', 'op' => 'contains', 'value' => 'Internet']];
same($controller->watches()->data[0]['rules'][0]['conditions'], [['field' => 'name', 'op' => 'starts', 'value' => 'Telekom']], 'Old rule loads in the editor');
same($controller->watches()->data[0]['rules'][0]['enabled'], true, 'Old rule is enabled');
$loaded = $controller->watches()->data[0]['rules'][0];
same($controller->rule(1, $loaded['conditions'], $loaded['match'], $loaded['priority'], 2, '', '', '', [], 'old')->status, 200, 'Old rule is saved from the editor');
same([Rule::conditions($stored()[0]), $stored()[0]['priority'], $stored()[0]['enabled']], [Rule::conditions($old), 5, true], 'Saving an old rule keeps its behavior');
$store($old);
same($controller->rule(1, $names, 'any', 7, 2)->status, 200, 'Rule is saved');
same($stored()[0], $old, 'Old rule is not rewritten');
same(array_diff_key($stored()[1], ['generation' => 1]), ['conditions' => [['field' => 'name', 'op' => 'contains', 'value' => 'internet']], 'match' => 'all',
	'priority' => 7, 'enabled' => true, 'tags' => [], 'grouping' => '', 'pattern' => '', 'target' => 2], 'Stored format');
same($controller->rule(1, $names, 'all', 5, 2)->status, 409, 'Duplicate rule');
same($controller->rule(1, [['field' => 'name', 'op' => 'starts', 'value' => 'Telekom']], 'all', 5, 2)->status, 409, 'Duplicate of an old rule');
$before = $config->values['rule_1'];
same($controller->rule(1, 'telekom', 'all', 5, 2)->status, 400, 'Invalid conditions');
same($controller->rule(1, $reminder['conditions'], 'all', '5', 2)->status, 400, 'Invalid priority');
same($controller->rule(1, [['field' => 'name', 'op' => 'contains', 'value' => 'other']], 'all', 5, 2, '', '{date}')->status, 400, 'Pattern without text condition');
same($controller->toggle(1, 'old', 'false')->status, 400, 'Invalid switch');
same($controller->toggle(1, 'other', false)->status, 409, 'Unknown rule');
same($config->values['rule_1'], $before, 'Rejected edits change nothing');
same($controller->toggle(1, 'old', false)->status, 200, 'Rule is switched off');
$off = $stored()[0];
same($off['enabled'], false, 'Switch is stored');
same(array_diff_key($off, ['enabled' => 1, 'generation' => 1]), array_diff_key($old, ['generation' => 1]), 'Switch keeps the rule');
same($preview(hash('sha256', $before))['status'], 'blocked', 'Switch invalidates queued jobs');
same($controller->rule(1, $names, 'all', 5, 2, '', '', '', [], 'old')->status, 409, 'Edit opened before the switch');
same($controller->toggle(1, 'old', true)->status, 409, 'Stale switch');
same($controller->rule(1, $reminder['conditions'], 'all', 3, 2, '', '', '', [], $off['generation'])->status, 200, 'Disabled rule can be edited');
same([$stored()[0]['enabled'], $stored()[0]['priority']], [false, 3], 'Edit keeps the rule disabled and in place');
