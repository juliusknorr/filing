<?php
declare(strict_types=1);
// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCP\Lock;
class ILockingProvider {
	public const LOCK_EXCLUSIVE = 1;
	public bool $locked = false;
	public function acquireLock($key) { assert(strlen($key) <= 64); assert(!$this->locked); $this->locked = true; }
	public function releaseLock() { assert($this->locked); $this->locked = false; }
}

namespace OCP\Files;
class Folder {
	public array $files = ['bill.pdf' => 'original'];
	public function getFirstNodeById($id) { return $id === 4 ? $this : null; }
	public function isReadable() { return true; }
	public function isCreatable() { return true; }
	public function getNonExistingName($name) { return isset($this->files[$name]) ? 'copy-' . $name : $name; }
	public function newFile($name, $data) { $this->files[$name] = $data; return new File($name); }
}
class File {
	public function __construct(private string $name) {}
	public function getName() { return $this->name; }
	public function getOwner() { return new \OCP\User('alice'); }
	public function getParent() { return $this; }
	public function getId() { return 4; }
	public function getEtag() { return 'etag'; }
}
class IRootFolder extends Folder {
	public function getUserFolder($uid) { return $this; }
}

namespace OCP\App;
class IAppManager {
	public function isEnabledForUser($app, $user) { return $app === 'mail' && $user === 'alice'; }
}

namespace OCP\EventDispatcher;
class Event {}
interface IEventListener {}

namespace OCP\AppFramework\Utility;
class ITimeFactory {
	public function getTime() { return 100; }
}

namespace OCP\BackgroundJob;
class QueuedJob {
	public function __construct(protected $time) {}
	public function execute($args) { $this->run($args); }
}
class IJobList {
	public array $queued = [];
	public array $scheduled = [];
	public function scheduleAfter($job, $after, $args) { $this->scheduled[] = [$after, $args]; }
	public function add($class, $args) { $this->queued[] = $args; }
}

namespace Psr\Log;
class LoggerInterface { public function warning($text, $context) {} }

namespace OCA\Mail\Events;
class NewMessagesSynchronized extends \OCP\EventDispatcher\Event {
	public function __construct(private int $box) {}
	public function getAccount() { return $this; }
	public function getUserId() { return 'alice'; }
	public function getMailbox() { return $this; }
	public function getId() { return $this->box; }
	public function getMessages() { return [new self(8)]; }
}

namespace OCP\Files\Events\Node;
class NodeCreatedEvent extends \OCP\EventDispatcher\Event {
	public function __construct(private $node) {}
	public function getNode() { return $this->node; }
}

namespace OCP;
class User {
	public function __construct(private string $uid) {}
	public function getUID() { return $this->uid; }
}
class IUserSession {
	public ?User $user = null;
	public function getUser() { return $this->user; }
}
class IUserManager {
	public function get($uid) { return $uid; }
}
class IConfig {
	public function deleteUserValue($uid, $app, $key) { unset($this->values[$key]); }
	public function getUserKeys($uid, $app) { return array_keys($this->values); }
	public array $values = ['watch_4' => 'yes', 'mail_4' => '7:current'];
	public function getUserValue($uid, $app, $key) { return $this->values[$key] ?? ''; }
	public function setUserValue($uid, $app, $key, $value) { $this->values[$key] = $value; }
}
class Server {
	public static array $names = [['inline', 'logo.png', 0], ['attachment', 'bill.pdf', 0], ['attachment', 'bill.pdf', 0]];
	public static function get($class) { return new self(); }
	public static ?\Closure $onMessage = null;
	public function getMessage($uid, $id) { self::$onMessage && (self::$onMessage)(); assert($uid === 'alice' && $id === 8); return $this; }
	public function getMailboxId() { return 7; }
	public function getMailbox($uid, $id) { assert($id === 7); return $this; }
	public function getId() { return 7; }
	public function getAccountId() { return 1; }
	public function find($uid, $id) { assert($uid === 'alice' && $id === 1); return $this; }
	public function findByUserId($uid) {}
	public function getMailboxes($account) {}
	public function getMailAttachments($account, $box, $item) {
		foreach (self::$names as [$disposition, $name, $size]) {
			yield new class($disposition, $name, $size) {
				public $contentId = 'cid';
				public function __construct(public string $disposition, private string $name, private int $size) {}
				public function getName() { return $this->name; }
				public function getType() { return str_contains($this->name, '.') ? 'application/octet-stream' : 'Application/PDF'; }
				public function getContent() { return str_pad("%PDF-1.4\n" . $this->disposition, $this->size); }
			};
		}
	}
}

namespace OCA\Mail;
class Attachment {
	public $disposition;
	public $contentId;
	public function getName() {}
	public function getType() {}
	public function getContent() {}
}

namespace OCA\Filing\Service;
class Classifier {
	public array $arrived = [];
	public function arrived($uid, $file) { $this->arrived[] = $file->getName(); }
}
require __DIR__ . '/../lib/Service/MailAdapter.php';
require __DIR__ . '/../lib/Service/MailImport.php';
require __DIR__ . '/../lib/Service/MailStatus.php';
require __DIR__ . '/../lib/Service/Rule.php';
require __DIR__ . '/../lib/Listener/Arrival.php';

assert(!MailAdapter::compatible());
class_alias(\OCP\Server::class, \OCA\Mail\Service\AccountService::class);
class_alias(\OCP\Server::class, \OCA\Mail\Service\MailManager::class);
assert(MailAdapter::compatible());
$config = new \OCP\IConfig();
$root = new \OCP\Files\IRootFolder();
$locks = new \OCP\Lock\ILockingProvider();
$mail = new MailAdapter(new \OCP\App\IAppManager(), new \OCP\IUserManager());
$status = new MailStatus($config);
$session = new \OCP\IUserSession();
$arrivals = new \OCP\BackgroundJob\IJobList();
$arrival = new \OCA\Filing\Listener\Arrival($config, $session, $arrivals, new \Psr\Log\LoggerInterface(), new Classifier());
$import = new MailImport($config, $root, $locks, $mail, $status, $arrival);
assert(MailImport::rejection('../bad.pdf', '%PDF-1.4') === 'type');
assert('type' === MailImport::rejection('bad.pdf', 'text'));
assert(MailImport::rejection('bad.png', '%PDF-1.4') === 'type');
assert(null === MailImport::rejection('test.PNG', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')));
assert(null === MailImport::rejection('test.jpeg', "\xff\xd8\xff\xe0\x00\x10JFIF\0" . str_repeat("\0", 40)));
assert($import->save('alice', 4, 8, null, '7:old') === 0);
assert(iterator_to_array($mail->parts('alice', 8, 9)) === []);
assert($import->save('alice', 4, 8, ['unselected']) === 0);
assert($import->save('alice', 4, 8, null, '7:current') === 1);
assert($root->files === ['bill.pdf' => 'original', 'copy-bill.pdf' => "%PDF-1.4\nattachment"]);
unset($root->files['copy-bill.pdf']);
assert($import->save('alice', 4, 8, [hash('sha256', "%PDF-1.4\nattachment")]) === 0);
assert(!$locks->locked);
unset($config->values['mail_4']);
assert($import->save('alice', 4, 8, null, '7:current') === 0);

require __DIR__ . '/../lib/Listener/MailSync.php';
$jobs = new \OCP\BackgroundJob\IJobList();
$listener = new \OCA\Filing\Listener\MailSync($config, $jobs, new \Psr\Log\LoggerInterface());
$listener->handle(new \OCA\Mail\Events\NewMessagesSynchronized(7));
$config->values['mail_4'] = '7:new';
$listener->handle(new \OCA\Mail\Events\NewMessagesSynchronized(9));
assert($jobs->queued === []);
$listener->handle(new \OCA\Mail\Events\NewMessagesSynchronized(7));
assert($jobs->queued === [['alice', 4, 8, '7:new']]);

require __DIR__ . '/../lib/BackgroundJob/ImportMessage.php';
$job = new \OCA\Filing\BackgroundJob\ImportMessage(new \OCP\AppFramework\Utility\ITimeFactory(), $import, $jobs, $status, new \Psr\Log\LoggerInterface());
unset($config->values['watch_4']);
$args = $jobs->queued[0];
foreach ([160, 400, 1900] as $index => $expected) {
	$job->execute($args);
	assert($status->failures('alice') === [4 => [8 => 'retrying']]);
	[$when, $args] = $jobs->scheduled[$index];
	assert($when === $expected && $args[4] === $index + 1);
}
$job->execute($args);
assert(count($jobs->scheduled) === 3);
assert($status->failures('alice') === [4 => [8 => 'failed']]);
$config->values['watch_4'] = 'yes';
$job->execute($jobs->queued[0]);
assert($status->failures('alice') === []);
$status->stop('alice', 4);
$job->execute($args);
assert(count($jobs->scheduled) === 3);

// Filing rules apply to cron imports, which run without a session user.
$config->values = ['watch_4' => 'yes', 'mail_4' => '7:rules', 'rule_4' => '{"rules":[{"prefix":"bill","target":5}]}'];
$root->files = [];
$import->save('alice', 4, 8, null, '7:rules');
assert(array_column($arrivals->queued, 0) === ['alice'] && $arrivals->queued[0][1] === 4);
// Files created by anyone else without a session, such as public uploads, stay in review.
$upload = new \OCP\Files\Events\Node\NodeCreatedEvent(new \OCP\Files\File('bill.pdf'));
$arrival->handle($upload);
assert(count($arrivals->queued) === 1);
$session->user = new \OCP\User('alice');
$arrival->handle($upload);
assert(count($arrivals->queued) === 2);
$arrival->queue('bob', new \OCP\Files\File('bill.pdf'));
assert(count($arrivals->queued) === 2);

// Skipped attachments are reported for automatic imports, inline images are not.
\OCP\Server::$names = [['inline', 'logo.png', 0], ['attachment', 'smime.p7s', 0], ['attachment', 'notes.docx', 0], ['attachment', "big\xff.pdf", 20 * 1024 * 1024 + 1]];
$import->save('alice', 4, 8, ['one message']);
assert($status->skipped('alice', 4) === []);
$import->save('alice', 4, 8, null, '7:rules');
$expected = [['name' => 'notes.docx', 'reason' => 'type'], ['name' => 'big?.pdf', 'reason' => 'size']];
assert($status->skipped('alice', 4) === $expected);
json_encode(iterator_to_array($mail->parts('alice', 8)), JSON_THROW_ON_ERROR);
$status->skip('alice', 4, '7:old', $expected);
assert(count($status->skipped('alice', 4)) === 2);
$status->skip('alice', 4, '7:rules', array_fill(0, 30, $expected[0]));
assert(count($status->skipped('alice', 4)) === 20);
$status->dismissSkipped('alice', 4);
assert($status->skipped('alice', 4) === []);

// Dismissing keeps pending retries.
$status->record('alice', 4, '7:rules', 8, 'failed');
$status->record('alice', 4, '7:rules', 9, 'retrying');
$status->dismissFailed('alice', 4);
assert($status->failures('alice') === [4 => [9 => 'retrying']]);
$status->skip('alice', 4, '7:rules', $expected);
$status->stop('alice', 4);
assert($status->failures('alice') === [] && $status->skipped('alice', 4) === []);

// An import that dies without an exception shows up as failed once it is overdue.
$config->values = ['watch_4' => 'yes', 'mail_4' => '7:crash'];
$status->begin('alice', 4, '7:crash', 8);
assert($status->failures('alice') === []);
$config->values['mailfail_4_8'] = '7:crash/importing:' . (time() - 3601);
assert($status->failures('alice') === [4 => [8 => 'failed']]);
$status->dismissFailed('alice', 4);
assert(!isset($config->values['mailfail_4_8']));
// The job marks the import before it touches Mail and clears the mark afterwards.
$seen = null;
\OCP\Server::$onMessage = function () use ($config, &$seen) { $seen = $config->values['mailfail_4_8'] ?? null; };
$job->execute(['alice', 4, 8, '7:crash']);
assert(str_starts_with((string)$seen, '7:crash/importing:'));
assert(!isset($config->values['mailfail_4_8']));
\OCP\Server::$onMessage = null;
$job->execute(['alice', 4, 8, '7:old']);
assert(!isset($config->values['mailfail_4_8']));
$config->values['mailfail_4_8'] = '7:crash/importing:' . (time() - 3500);
assert($status->failures('alice') === []);

// PDFs count as documents even when the mail client sends them inline.
\OCP\Server::$names = [['INLINE', 'logo.png', 0], ['INLINE', 'Scan.PDF', 0], ['', 'cid.pdf', 0], ['', 'cid.png', 0], ['inline', '', 0]];
assert(array_map(fn ($part) => [$part['name'], $part['skipped'] ?? null], iterator_to_array($mail->parts('alice', 8), false))
	=== [['Scan.PDF', null], ['cid.pdf', null], ['', 'type']]);
