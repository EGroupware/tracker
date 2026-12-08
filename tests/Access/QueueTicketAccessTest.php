<?php
/**
 * EGroupware Tracker: what a technician of one queue can do with tickets of another queue
 *
 * @link https://www.egroupware.org
 * @package tracker
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\Tracker\Access;

require_once __DIR__.'/../../../api/tests/LoggedInTest.php';
require_once __DIR__.'/../../../api/tests/AclFixtureTrait.php';

use EGroupware\Api;
use EGroupware\Api\AclFixtureTrait;
use EGroupware\Api\LoggedInTest;

/**
 * With queue ACL enabled, a technician of queue QA has no access to queue QB, whose only user is the owner:
 * - batch link titles (Link::titles(), used by link lists and the link widget) give no title for a private
 *   ticket of QB, while titles of QA tickets are returned;
 * - editing a reply through ajax_update_reply() changes nothing, if the reply belongs to a ticket of QB,
 *   even when the ticket passed for the rights check is the technician's own QA ticket;
 * - creating a ticket in QB over REST is refused, while creating one in QA works.
 *
 * Owner and actor are fresh accounts in test groups only (not in Default), with the tracker run right only.
 * Queues QA and QB are fresh categories; the tracker config (queue ACL, technicians, users) is restored after
 * each test. Tickets TA (QA) and TB (QB, private) of the owner and a reply on each are inserted directly, so no
 * notification is sent. Tickets, replies, history and queues are deleted in tearDown().
 */
class QueueTicketAccessTest extends LoggedInTest
{
	use AclFixtureTrait;

	const APP = 'tracker';

	/** @var int[] queue name => cat_id */
	protected $queues = [];

	/** @var int[] ticket name => tr_id */
	protected $tickets = [];

	/** @var int[] reply name => reply_id */
	protected $replies = [];

	/** @var int */
	protected $owner;

	/** @var int */
	protected $actor;

	/** @var string unique tag of this test's fixtures */
	protected $tag;

	protected function setUp() : void
	{
		parent::setUp();
		$this->tag = 'acltest_'.bin2hex(random_bytes(3));
		$this->owner = $this->createTestAccount();
		$this->actor = $this->createTestAccount();
		$group = $this->createTestGroup([$this->owner, $this->actor]);
		$this->isolateTestAccount($this->owner, [$group], [self::APP]);
		$this->isolateTestAccount($this->actor, [$group], [self::APP]);

		$cats = new Api\Categories(Api\Categories::GLOBAL_ACCOUNT, self::APP);
		foreach(['QA', 'QB'] as $q)
		{
			$this->queues[$q] = (int)$cats->add(['name' => "{$this->tag} $q", 'parent' => 0, 'access' => 'public',
				'data' => ['type' => 'tracker']]);
			$this->assertNotEmpty($this->queues[$q], "could not create queue $q");
		}
		$config = Api\Config::read(self::APP);
		$this->setConfig(self::APP, 'enabled_queue_acl_access', true);
		$technicians = (array)($config['technicians'] ?? []);
		$technicians[$this->queues['QA']] = [$this->actor];
		$technicians[$this->queues['QB']] = [];
		$this->setConfig(self::APP, 'technicians', $technicians);
		$users = (array)($config['users'] ?? []);
		$users[$this->queues['QA']] = [];
		$users[$this->queues['QB']] = [$this->owner];
		$this->setConfig(self::APP, 'users', $users);
		Api\Cache::unsetInstance(self::APP, 'staff_cache');

		$db = $GLOBALS['egw']->db;
		$now = time();
		foreach(['TA' => ['QA', 0], 'TB' => ['QB', 1]] as $t => [$q, $private])
		{
			$db->insert('egw_tracker', [
				'tr_summary'     => "{$this->tag} $t summary",
				'tr_tracker'     => $this->queues[$q],
				'tr_status'      => \tracker_bo::STATUS_OPEN,
				'tr_description' => 'created by '.__CLASS__,
				'tr_private'     => $private,
				'tr_creator'     => $this->owner,
				'tr_created'     => $now,
				'tr_modified'    => $now,
				'tr_modifier'    => $this->owner,
			], false, __LINE__, __FILE__, self::APP);
			$this->tickets[$t] = (int)$db->get_last_insert_id('egw_tracker', 'tr_id');
			$db->insert('egw_tracker_replies', [
				'tr_id'         => $this->tickets[$t],
				'reply_creator' => $this->owner,
				'reply_created' => $now,
				'reply_message' => "{$this->tag} reply of $t",
				'reply_visible' => 0,
			], false, __LINE__, __FILE__, self::APP);
			$this->replies['R'.substr($t, 1)] = (int)$db->get_last_insert_id('egw_tracker_replies', 'reply_id');
		}
	}

	protected function tearDown() : void
	{
		try
		{
			$db = $GLOBALS['egw']->db;
			$ids = array_values($this->tickets);
			if ($this->queues)
			{
				foreach($db->select('egw_tracker', 'tr_id', ['tr_tracker' => array_values($this->queues)],
					__LINE__, __FILE__, false, '', self::APP) as $row)
				{
					$ids[] = (int)$row['tr_id'];
				}
			}
			$ids = array_values(array_unique(array_filter($ids)));
			if ($ids)
			{
				foreach(['egw_tracker_replies', 'egw_tracker_assignee', 'egw_tracker_extra', 'egw_tracker'] as $table)
				{
					$db->delete($table, ['tr_id' => $ids], __LINE__, __FILE__, self::APP);
				}
				$db->delete('egw_history_log', ['history_appname' => self::APP, 'history_record_id' => $ids], __LINE__, __FILE__);
				foreach($ids as $id)
				{
					Api\Link::unlink(0, self::APP, $id, '', '', '', false);
				}
			}
			$cats = new Api\Categories(Api\Categories::GLOBAL_ACCOUNT, self::APP);
			foreach($this->queues as $cat_id)
			{
				$cats->delete($cat_id);
			}
			$this->queues = $this->tickets = $this->replies = [];
		}
		finally
		{
			$this->restoreAclFixtures();
			Api\Cache::unsetInstance(self::APP, 'staff_cache');
			parent::tearDown();
		}
	}

	/**
	 * Run a callback logged in as the actor
	 *
	 * Config and categories are read again from the database first: a concurrent process may have cached
	 * them from before this test set up its queues.
	 */
	protected function asActor(callable $callback)
	{
		return $this->asTestAccount($this->actor, function() use ($callback)
		{
			Api\Config::init_static(true);
			Api\Categories::invalidate_cache();
			Api\Cache::unsetInstance(self::APP, 'staff_cache');
			return $callback();
		});
	}

	protected function replyMessage(int $reply_id) : ?string
	{
		$message = $GLOBALS['egw']->db->select('egw_tracker_replies', 'reply_message', ['reply_id' => $reply_id],
			__LINE__, __FILE__, false, '', self::APP)->fetchColumn();
		return $message === false ? null : $message;
	}

	/**
	 * Batch link titles of the tickets, as the logged-in user
	 */
	protected function titles(array $ids) : array
	{
		Api\Link::init_static(true);
		return Api\Link::titles(self::APP, $ids);
	}

	public function testLinkTitlesHidePrivateTicketOfUnreadableQueue()
	{
		$tb = $this->tickets['TB'];
		$titles = $this->asActor(function() use ($tb)
		{
			$this->assertEmpty((new \tracker_bo())->read($tb), 'the actor can not read the ticket');
			return $this->titles([$tb]);
		});
		$this->assertEmpty($titles[$tb] ?? null, 'no title of a private ticket in a queue the actor has no access to');
	}

	public function testLinkTitlesOfReadableQueue()
	{
		['TA' => $ta, 'TB' => $tb] = $this->tickets;
		$titles = $this->asActor(fn() => $this->titles([$ta, $tb]));
		$this->assertStringContainsString("{$this->tag} TA summary", (string)$titles[$ta], 'title of a ticket in the own queue');
		$this->assertEmpty($titles[$tb] ?? null, 'still no title of the other queue\'s ticket in the same batch');
	}

	public function testTechnicianCanNotEditReplyOfAnotherQueue()
	{
		['TA' => $ta] = $this->tickets;
		$rb = $this->replies['RB'];
		$before = $this->replyMessage($rb);
		$marker = "{$this->tag} overwritten";
		$this->asActor(function() use ($marker, $ta, $rb)
		{
			Api\Json\Response::get()->initResponseArray();
			// rights are checked on the actor's own QA ticket, the reply belongs to the private QB ticket
			(new \tracker_ui())->ajax_update_reply($marker, $ta, $rb);
		});
		$this->assertSame($before, $this->replyMessage($rb), 'the reply of the other queue\'s ticket is unchanged');
	}

	public function testTechnicianEditsReplyOfOwnQueue()
	{
		['TA' => $ta] = $this->tickets;
		$ra = $this->replies['RA'];
		$marker = "{$this->tag} edited";
		$this->asActor(function() use ($marker, $ta, $ra)
		{
			Api\Json\Response::get()->initResponseArray();
			(new \tracker_ui())->ajax_update_reply($marker, $ta, $ra);
		});
		$this->assertSame($marker, $this->replyMessage($ra), 'a technician of the queue edits the reply');
	}

	/**
	 * REST POST into the logged-in user's tracker collection, run in this process as groupdav.php does
	 *
	 * In-process, as web workers cache the tracker config and would not know the test queues.
	 * The app handler is cached per process, so it gets a bo of the current user.
	 *
	 * @return array [status, body]
	 */
	protected function restCreate(string $title, int $queue) : array
	{
		$server = $_SERVER;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_CONTENT_TYPE'] = $_SERVER['CONTENT_TYPE'] = 'application/json';
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$lid = $GLOBALS['egw_info']['user']['account_lid'];
		$options = ['path' => "/$lid/tracker/", 'content' => json_encode(['title' => $title, 'tracker' => $queue, 'notify' => false]),
			'content_type' => 'application/json'];
		$caldav = new Api\CalDAV();
		restore_exception_handler();	// set by the constructor for web requests
		// the handler is cached for the process and its bo holds the user and queues it was created for
		$handler = Api\CalDAV\Handler::app_handler(self::APP, $caldav);
		(new \ReflectionProperty($handler, 'bo'))->setValue($handler, new \tracker_bo());
		ob_start();
		try
		{
			$status = $caldav->POST($options);
		}
		finally
		{
			$body = ob_get_clean();
			$_SERVER = $server;
			unset($_GET['add-member']);	// set by POST()
		}
		return [$status, $body];
	}

	protected function ticketQueue(string $title) : ?int
	{
		$queue = $GLOBALS['egw']->db->select('egw_tracker', 'tr_tracker', ['tr_summary' => $title],
			__LINE__, __FILE__, false, '', self::APP)->fetchColumn();
		return $queue === false ? null : (int)$queue;
	}

	public function testRestCreateInQueueWithoutRightsIsRefused()
	{
		$title = "{$this->tag} rest QB";
		[$status] = $this->asActor(fn() => $this->restCreate($title, $this->queues['QB']));
		$this->assertNull($this->ticketQueue($title), "no ticket created in a queue the actor has no rights on ($status)");
	}

	public function testRestCreateInOwnQueue()
	{
		$title = "{$this->tag} rest QA";
		[$status, $body] = $this->asActor(fn() => $this->restCreate($title, $this->queues['QA']));
		$this->assertSame($this->queues['QA'], $this->ticketQueue($title), "ticket created in the own queue ($status: $body)");
	}
}
