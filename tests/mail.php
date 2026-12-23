<?php
declare(strict_types=1);
// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCP\Lock;
class ILockingProvider {
	public const LOCK_EXCLUSIVE = 1;
	public bool $locked = false;
	public function acquireLock() { assert(!$this->locked); $this->locked = true; }
	public function releaseLock() { assert($this->locked); $this->locked = false; }
}

namespace OCP\Files;
class Folder {
	public array $files = ['bill.pdf' => 'original'];
	public function getFirstNodeById($id) { return $id === 4 ? $this : null; }
	public function isReadable() { return true; }
	public function isCreatable() { return true; }
	public function getNonExistingName($name) { return isset($this->files[$name]) ? 'copy-' . $name : $name; }
	public function newFile($name, $data) { $this->files[$name] = $data; }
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

namespace OCP;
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
	public static function get($class) { return new self(); }
	public function getMessage($uid, $id) { assert($uid === 'alice' && $id === 8); return $this; }
	public function getMailboxId() { return 7; }
	public function getMailbox($uid, $id) { assert($id === 7); return $this; }
	public function getId() { return 7; }
	public function getAccountId() { return 1; }
	public function find($uid, $id) { assert($uid === 'alice' && $id === 1); return $this; }
	public function findByUserId($uid) {}
	public function getMailboxes($account) {}
	public function getMailAttachments($account, $box, $item) {
		foreach (['inline', 'attachment', 'attachment'] as $disposition) {
			yield new class($disposition) {
				public $contentId = null;
				public function __construct(public string $disposition) {}
				public function getName() { return 'bill.pdf'; }
				public function getContent() { return "%PDF-1.4\n" . $this->disposition; }
			};
		}
	}
}

namespace OCA\Mail;
class Attachment {
	public $disposition;
	public $contentId;
	public function getName() {}
	public function getContent() {}
}

namespace OCA\Filing\Service;
require __DIR__ . '/../lib/Service/MailAdapter.php';
require __DIR__ . '/../lib/Service/MailImport.php';

assert(!MailAdapter::compatible());
class_alias(\OCP\Server::class, \OCA\Mail\Service\AccountService::class);
class_alias(\OCP\Server::class, \OCA\Mail\Service\MailManager::class);
assert(MailAdapter::compatible());
$config = new \OCP\IConfig();
$root = new \OCP\Files\IRootFolder();
$locks = new \OCP\Lock\ILockingProvider();
$mail = new MailAdapter(new \OCP\App\IAppManager(), new \OCP\IUserManager());
$import = new MailImport($config, $root, $locks, $mail);
assert(!MailImport::accepts('../bad.pdf', '%PDF-1.4'));
assert(!MailImport::accepts('bad.pdf', 'text'));
assert(!MailImport::accepts('bad.png', '%PDF-1.4'));
assert(MailImport::accepts('test.PNG', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')));
assert(MailImport::accepts('test.jpeg', "\xff\xd8\xff\xe0\x00\x10JFIF\0" . str_repeat("\0", 40)));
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

require __DIR__ . '/../lib/Service/MailStatus.php';
require __DIR__ . '/../lib/BackgroundJob/ImportMessage.php';
$status = new MailStatus($config);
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
