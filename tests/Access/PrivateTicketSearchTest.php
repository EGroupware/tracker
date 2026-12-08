<?php
/**
 * EGroupware Tracker: private tickets in the ticket list and link search, with several queues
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
 * search() decides per queue whether a private ticket is visible: a queue admin sees the private tickets of the
 * queues they administer, not those of the other queues searched with them, whatever the order of the queues in
 * the filter, and also when no queue is filtered (all queues). Assignees always see their tickets. The link search
 * applies the same rule.
 * Escalations and mail-reply matching set private_acl_per_queue = false and keep the previous rule: an admin of
 * any queue sees the private tickets of every queue.
 *
 * The actor is a user of queues QP and QL and admin of QL only. Private tickets of the owner, inserted directly
 * (no notifications): TP in QP, TL in QL, and TPA in QP, assigned to the actor and the bystander.
 * Owner, actor and bystander are fresh accounts in a test group only (not in Default), with the tracker run right.
 * Queues are fresh categories, the tracker config is restored and tickets and queues are deleted in tearDown().
 */
class PrivateTicketSearchTest extends LoggedInTest
{
	use AclFixtureTrait;

	const APP = 'tracker';

	/** @var int[] queue name => cat_id */
	protected $queues = [];

	/** @var int[] ticket name => tr_id */
	protected $tickets = [];

	/** @var int */
	protected $actor;

	/** @var int */
	protected $bystander;

	/** @var string unique tag of this test's fixtures */
	protected $tag;

	protected function setUp() : void
	{
		parent::setUp();
		$this->tag = 'acltest_'.bin2hex(random_bytes(3));
		$owner = $this->createTestAccount();
		$this->actor = $this->createTestAccount();
		$this->bystander = $this->createTestAccount();
		$group = $this->createTestGroup([$owner, $this->actor, $this->bystander]);
		foreach([$owner, $this->actor, $this->bystander] as $account_id)
		{
			$this->isolateTestAccount($account_id, [$group], [self::APP]);
		}

		$cats = new Api\Categories(Api\Categories::GLOBAL_ACCOUNT, self::APP);
		foreach(['QP', 'QL'] as $q)
		{
			$this->queues[$q] = (int)$cats->add(['name' => "{$this->tag} $q", 'parent' => 0, 'access' => 'public',
				'data' => ['type' => 'tracker']]);
			$this->assertNotEmpty($this->queues[$q], "could not create queue $q");
		}
		$config = Api\Config::read(self::APP);
		$this->setConfig(self::APP, 'enabled_queue_acl_access', true);
		$users = (array)($config['users'] ?? []);
		$users[$this->queues['QP']] = [$owner, $this->actor, $this->bystander];
		$users[$this->queues['QL']] = [$owner, $this->actor];
		$this->setConfig(self::APP, 'users', $users);
		$admins = (array)($config['admins'] ?? []);
		$admins[$this->queues['QP']] = [];
		$admins[$this->queues['QL']] = [$this->actor];
		$this->setConfig(self::APP, 'admins', $admins);
		Api\Cache::unsetInstance(self::APP, 'staff_cache');

		$db = $GLOBALS['egw']->db;
		$now = time();
		foreach(['TP' => 'QP', 'TL' => 'QL', 'TPA' => 'QP'] as $t => $q)
		{
			$db->insert('egw_tracker', [
				'tr_summary'     => "{$this->tag} $t private summary",
				'tr_tracker'     => $this->queues[$q],
				'tr_status'      => \tracker_bo::STATUS_OPEN,
				'tr_description' => 'created by '.__CLASS__,
				'tr_private'     => 1,
				'tr_creator'     => $owner,
				'tr_created'     => $now,
				'tr_modified'    => $now,
				'tr_modifier'    => $owner,
			], false, __LINE__, __FILE__, self::APP);
			$this->tickets[$t] = (int)$db->get_last_insert_id('egw_tracker', 'tr_id');
		}
		foreach([$this->actor, $this->bystander] as $account_id)
		{
			$db->insert('egw_tracker_assignee', ['tr_id' => $this->tickets['TPA'], 'tr_assigned' => $account_id],
				false, __LINE__, __FILE__, self::APP);
		}
	}

	protected function tearDown() : void
	{
		try
		{
			$db = $GLOBALS['egw']->db;
			if (($ids = array_values($this->tickets)))
			{
				foreach(['egw_tracker_replies', 'egw_tracker_assignee', 'egw_tracker_extra', 'egw_tracker'] as $table)
				{
					$db->delete($table, ['tr_id' => $ids], __LINE__, __FILE__, self::APP);
				}
				$db->delete('egw_history_log', ['history_appname' => self::APP, 'history_record_id' => $ids], __LINE__, __FILE__);
			}
			$cats = new Api\Categories(Api\Categories::GLOBAL_ACCOUNT, self::APP);
			foreach($this->queues as $cat_id)
			{
				$cats->delete($cat_id);
			}
			$this->queues = $this->tickets = [];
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

	/**
	 * Names of the fixture tickets search() returns for the filter, as the logged-in user
	 *
	 * @param array $filter
	 * @param bool $per_queue value of private_acl_per_queue
	 * @return string[] eg. ['TL', 'TPA']
	 */
	protected function search(array $filter, bool $per_queue = true) : array
	{
		$bo = new \tracker_bo();
		$bo->private_acl_per_queue = $per_queue;
		$ids = array_map(static fn($row) => (int)$row['tr_id'],
			array_values((array)$bo->search('', false, '', '', '', false, 'AND', false, $filter)));
		return $this->names($ids);
	}

	protected function names(array $ids) : array
	{
		$names = array_keys(array_intersect($this->tickets, $ids));
		sort($names);
		return $names;
	}

	public function testAdminQueueListedLastShowsOnlyItsPrivateTickets()
	{
		['QP' => $qp, 'QL' => $ql] = $this->queues;
		$found = $this->asActor(fn() => $this->search(['tr_tracker' => [$qp, $ql]]));
		$this->assertSame(['TL', 'TPA'], $found, 'private tickets of QL (admin) and the assigned one, not TP of QP');
	}

	public function testAdminQueueListedFirstShowsOnlyItsPrivateTickets()
	{
		['QP' => $qp, 'QL' => $ql] = $this->queues;
		$found = $this->asActor(fn() => $this->search(['tr_tracker' => [$ql, $qp]]));
		$this->assertSame(['TL', 'TPA'], $found, 'the order of the queues makes no difference');
	}

	public function testAssigneeFilterShowsAssignedPrivateTicket()
	{
		['QP' => $qp, 'QL' => $ql] = $this->queues;
		$found = $this->asActor(fn() => [
			'admin last'  => $this->search(['tr_tracker' => [$qp, $ql], 'tr_assigned' => $this->bystander]),
			'admin first' => $this->search(['tr_tracker' => [$ql, $qp], 'tr_assigned' => $this->bystander]),
		]);
		$this->assertSame(['admin last' => ['TPA'], 'admin first' => ['TPA']], $found,
			'the actor is assigned too, so the private ticket shows with a filter on another assignee');
	}

	public function testAllQueuesShowOnlyPrivateTicketsOfAdminQueue()
	{
		$found = $this->asActor(fn() => $this->search([]));
		$this->assertSame(['TL', 'TPA'], $found, 'no queue filter: TP of QP stays hidden');
	}

	public function testLinkSearchHidesPrivateTicketOfOtherQueue()
	{
		$found = $this->asActor(function()
		{
			$options = [];
			// legacy: the SQL search, the fixtures are not in the fulltext index
			return $this->names(array_keys((array)Api\Link::query(self::APP, "legacy:{$this->tag}", $options)));
		});
		$this->assertSame(['TL', 'TPA'], $found, 'TP of QP is not found, the tickets of the admin queue and the assigned one are');
	}

	public function testWithoutPerQueueRuleAdminOfAnyQueueSeesAllPrivateTickets()
	{
		['QP' => $qp, 'QL' => $ql] = $this->queues;
		$found = $this->asActor(function() use ($qp, $ql)
		{
			$subject = 'Re: Queue #'.$this->tickets['TP'].": {$this->tag} TP private summary";
			return [
				'all queues'   => $this->search([], false),
				'admin last'   => $this->search(['tr_tracker' => [$qp, $ql]], false),
				// mail replies are matched to the ticket by its subject
				'mail reply'   => $this->names([(int)(new \tracker_bo())->get_ticketId($subject)]),
			];
		});
		$this->assertSame([
			'all queues' => ['TL', 'TP', 'TPA'],
			'admin last' => ['TL', 'TP', 'TPA'],
			'mail reply' => ['TP'],
		], $found);
	}
}
