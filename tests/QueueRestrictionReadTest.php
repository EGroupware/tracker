<?php
/**
 * Tracker: a single ticket is only readable where the list would show it
 *
 * @link https://www.egroupware.org
 * @package tracker
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\Tracker;

use EGroupware\Api;
use EGroupware\Api\AclFixtureTrait;
use EGroupware\Api\LoggedInTest;

require_once realpath(__DIR__ . '/../../api/tests/LoggedInTest.php');
require_once realpath(__DIR__ . '/../../api/tests/AclFixtureTrait.php');

/**
 * tracker_bo::read() applies the queue's visibility rules, the same as the ticket list:
 * - with queue ACL enabled, only the queue's users and staff see its tickets
 * - "creator" restriction: only the creator, assignees and technicians see a ticket
 * - "group" restriction: only members of the ticket's group, assignees and technicians see it
 * Technicians and admins of the queue see every ticket, and so do system runs (user 0).
 *
 * The test sets up its own queue and a ticket created by another account, a test account. The
 * test user is a user of the queue, but no technician or admin; queue 0's users, technicians and
 * admins, which apply to every queue, are emptied for the test. The tracker config is restored afterwards.
 * Each case checks read() against the list (search() filtered to the queue), as the list is what
 * the user can see.
 */
class QueueRestrictionReadTest extends LoggedInTest
{
	use AclFixtureTrait;

	protected $queue;
	protected $creator;
	protected $tr_id;
	protected $had_admin;
	protected $me;

	protected function setUp() : void
	{
		$this->had_admin = $GLOBALS['egw_info']['user']['apps']['admin'] ?? null;
		unset($GLOBALS['egw_info']['user']['apps']['admin']);
		$this->me = (int)$GLOBALS['egw_info']['user']['account_id'];
		$this->creator = $this->otherAccountId();

		$cats = new Api\Categories(Api\Categories::GLOBAL_ACCOUNT, 'tracker');
		$this->queue = (int)$cats->add(['name' => 'QueueRestrictionReadTest', 'parent' => 0, 'access' => 'public',
			'data' => ['type' => 'tracker']]);
		$this->assertNotEmpty($this->queue, 'could not create the test queue');

		$config = Api\Config::read('tracker');
		foreach(['admins', 'technicians'] as $name)
		{
			$staff = (array)($config[$name] ?? []);
			$staff[0] = $staff[$this->queue] = [];
			$this->setConfig('tracker', $name, $staff);
		}
		$users = (array)($config['users'] ?? []);
		$users[0] = [];
		$this->setConfig('tracker', 'users', $users);
		$this->setUsers([$this->me]);
		$this->restrict([]);
		$this->setConfig('tracker', 'enabled_queue_acl_access', false);

		$this->tr_id = $this->makeTicket();
	}

	protected function tearDown() : void
	{
		if ($this->had_admin !== null) $GLOBALS['egw_info']['user']['apps']['admin'] = $this->had_admin;
		if ($this->tr_id)
		{
			foreach(['egw_tracker', 'egw_tracker_assignee'] as $table)
			{
				$GLOBALS['egw']->db->delete($table, ['tr_id' => $this->tr_id], __LINE__, __FILE__, 'tracker');
			}
		}
		$this->restoreAclFixtures();
		Api\Cache::unsetInstance('tracker', 'staff_cache');
		if ($this->queue)
		{
			(new Api\Categories(Api\Categories::GLOBAL_ACCOUNT, 'tracker'))->delete($this->queue);
		}
	}

	protected function setUsers(array $users) : void
	{
		$config = Api\Config::read('tracker');
		$all = (array)($config['users'] ?? []);
		$all[$this->queue] = $users;
		$this->setConfig('tracker', 'users', $all);
		Api\Cache::unsetInstance('tracker', 'staff_cache');
	}

	protected function setTechnicians(array $technicians) : void
	{
		$config = Api\Config::read('tracker');
		$all = (array)($config['technicians'] ?? []);
		$all[$this->queue] = $technicians;
		$this->setConfig('tracker', 'technicians', $all);
		Api\Cache::unsetInstance('tracker', 'staff_cache');
	}

	/**
	 * @param array $restrictions eg. ['creator' => true] or ['group' => true]
	 */
	protected function restrict(array $restrictions) : void
	{
		$config = Api\Config::read('tracker');
		$all = (array)($config['restrictions'] ?? []);
		$all[$this->queue] = $restrictions;
		$this->setConfig('tracker', 'restrictions', $all);
	}

	/**
	 * A ticket in the test queue, created by the other account, in a group the test user is no member of
	 */
	protected function makeTicket() : int
	{
		$bo = new \tracker_bo();
		$bo->init();
		$bo->data = [
			'tr_summary'     => 'QueueRestrictionReadTest',
			'tr_tracker'     => $this->queue,
			'tr_status'      => \tracker_bo::STATUS_OPEN,
			'tr_assigned'    => [],
			'tr_description' => 'created by tracker/tests/QueueRestrictionReadTest.php',
		];
		$this->assertSame(0, $bo->save(), 'could not create the test ticket');
		$tr_id = (int)$bo->data['tr_id'];
		$GLOBALS['egw']->db->update('egw_tracker', [
			'tr_creator' => $this->creator,
			'tr_group'   => $this->otherGroup(),
		], ['tr_id' => $tr_id], __LINE__, __FILE__, 'tracker');
		return $tr_id;
	}

	/**
	 * A group the test user is no member of
	 */
	protected function otherGroup() : int
	{
		$mine = $GLOBALS['egw']->accounts->memberships($this->me, true);
		foreach($GLOBALS['egw']->accounts->search(['type' => 'groups', 'start' => false]) as $group)
		{
			if (!in_array($group['account_id'], $mine)) return (int)$group['account_id'];
		}
		$this->markTestSkipped('needs a group the test user is no member of');
	}

	protected function setTicket(array $values) : void
	{
		$GLOBALS['egw']->db->update('egw_tracker', $values, ['tr_id' => $this->tr_id], __LINE__, __FILE__, 'tracker');
	}

	protected function assign(int $account_id) : void
	{
		$GLOBALS['egw']->db->insert('egw_tracker_assignee', ['tr_id' => $this->tr_id, 'tr_assigned' => $account_id],
			false, __LINE__, __FILE__, 'tracker');
	}

	/**
	 * Check read() and the list agree the test user can, or cannot, see the ticket
	 */
	protected function assertVisible(bool $expected, string $message) : void
	{
		Api\Cache::unsetInstance('tracker', 'staff_cache');
		$bo = new \tracker_bo();
		$rows = $bo->search('', false, '', '', '', false, 'AND', false,
			['tr_id' => $this->tr_id, 'tr_tracker' => $this->queue]);
		$this->assertSame($expected, (bool)$rows, 'list: ' . $message);

		$bo = new \tracker_bo();
		$this->assertSame($expected, (bool)$bo->read($this->tr_id), 'read(): ' . $message);
	}

	public function testUnrestrictedQueueTicketIsReadable()
	{
		$this->assertVisible(true, 'a queue without restrictions shows every ticket');
	}

	public function testCreatorRestrictionHidesOthersTicket()
	{
		$this->restrict(['creator' => true]);
		$this->assertVisible(false, 'only the creator may see the ticket');
	}

	public function testCreatorRestrictionShowsOwnTicket()
	{
		$this->restrict(['creator' => true]);
		$this->setTicket(['tr_creator' => $this->me]);
		$this->assertVisible(true, 'the creator sees the ticket');
	}

	public function testCreatorRestrictionShowsAssignedTicket()
	{
		$this->restrict(['creator' => true]);
		$this->assign($this->me);
		$this->assertVisible(true, 'an assignee sees the ticket');
	}

	public function testGroupRestrictionHidesOtherGroupsTicket()
	{
		$this->restrict(['group' => true]);
		$this->assertVisible(false, 'only members of the ticket group may see the ticket');
	}

	public function testGroupRestrictionShowsOwnGroupsTicket()
	{
		$this->restrict(['group' => true]);
		$this->setTicket(['tr_group' => $GLOBALS['egw']->accounts->id2name($this->me, 'account_primary_group')]);
		$this->assertVisible(true, 'members of the ticket group see the ticket');
	}

	public function testTechnicianSeesRestrictedTicket()
	{
		$this->restrict(['creator' => true, 'group' => true]);
		$this->setTechnicians([$this->me]);
		$this->assertVisible(true, 'technicians see every ticket of their queue');
	}

	public function testQueueAclHidesTicketFromNonUser()
	{
		$this->setConfig('tracker', 'enabled_queue_acl_access', true);
		$this->setUsers([$this->creator]);
		$this->assertVisible(false, 'with queue ACL, only the queue users see its tickets');
	}

	public function testQueueAclShowsTicketToUser()
	{
		$this->setConfig('tracker', 'enabled_queue_acl_access', true);
		$this->assertVisible(true, 'a queue user sees its tickets');
	}

	public function testSystemRunReadsRestrictedTicket()
	{
		$this->restrict(['creator' => true]);
		$this->setConfig('tracker', 'enabled_queue_acl_access', true);
		$this->setUsers([$this->creator]);
		$bo = new \tracker_bo();
		$bo->user = 0;
		$this->assertNotEmpty($bo->read($this->tr_id), 'system runs (user 0) are not restricted');
	}

	public function testShareLinkShowsRestrictedTicket()
	{
		if (!class_exists(\EGroupware\Stylite\Link\Sharing::class))
		{
			$this->markTestSkipped('Sharing entries is EPL only (stylite)');
		}
		$this->restrict(['creator' => true]);
		$this->assertEmpty((new \tracker_bo())->read($this->tr_id), 'control: restricted ticket is hidden');

		// open an entry-share link of the ticket in this session, as Api\Sharing::login() does
		$db = $GLOBALS['egw']->db;
		$token = bin2hex(random_bytes(12));
		$db->insert('egw_sharing', [
			'share_token' => $token, 'share_path' => 'tracker::'.$this->tr_id, 'share_owner' => $this->creator,
			'share_writable' => 0, 'share_created' => new Api\DateTime('now'), 'share_modified' => new Api\DateTime('now'),
		], false, __LINE__, __FILE__, 'api');
		$share = $db->select('egw_sharing', '*', ['share_token' => $token], __LINE__, __FILE__)->fetch();
		$backup = $GLOBALS['egw']->sharing ?? null;
		$GLOBALS['egw']->sharing = [$token => Api\Sharing::factory($share)];
		try
		{
			$this->assertNotEmpty((new \tracker_bo())->read($this->tr_id), 'the share link opens the ticket');

			// the ticket's files only with a link including them (tracker_bo::file_access() caches per ticket)
			$files = function()
			{
				return (new Api\Vfs\Links\StreamWrapper())->check_extended_acl(
					Api\Vfs\Links\StreamWrapper::PREFIX.'/apps/tracker/'.$this->tr_id, Api\Vfs::READABLE);
			};
			$this->assertTrue(Api\Link::file_access('tracker', $this->tr_id), 'entry level');
			$this->assertFalse((bool)$files(), 'link without files: no files');
			$db->update('egw_sharing', ['share_writable' => Api\Link\Sharing::SHARE_FILES], ['share_token' => $token], __LINE__, __FILE__);
			$this->assertTrue((bool)$files(), 'link with files');
		}
		finally
		{
			if (isset($backup)) $GLOBALS['egw']->sharing = $backup; else unset($GLOBALS['egw']->sharing);
			$db->delete('egw_sharing', ['share_token' => $token], __LINE__, __FILE__);
		}
	}

	public function testAssigneeReadsTicketOfQueueTheyAreNoUserOf()
	{
		$this->setConfig('tracker', 'enabled_queue_acl_access', true);
		$this->setUsers([$this->creator]);
		$this->assign($this->me);
		$this->assertNotEmpty((new \tracker_bo())->read($this->tr_id), 'an assignee is never restricted');
	}

	public function testRightsCheckOnRowHonoursRestriction()
	{
		$this->restrict(['creator' => true]);
		$bo = new \tracker_bo();
		$row = $bo->file_access_rows([$this->tr_id])[$this->tr_id];
		$this->assertFalse($bo->check_rights(TRACKER_USER, null, $row),
			'the attachment check passes the row, without read()');
		$this->assertFalse($bo->file_access($this->tr_id, Api\Acl::READ), 'no access to the attachments');
	}

	public function testRightsCheckOnRowOfVisibleTicket()
	{
		$bo = new \tracker_bo();
		$row = $bo->file_access_rows([$this->tr_id])[$this->tr_id];
		$this->assertTrue($bo->check_rights(TRACKER_USER, null, $row));
	}

	public function testRightsCheckByIdHonoursRestriction()
	{
		$this->restrict(['creator' => true]);
		$bo = new \tracker_bo();
		$this->assertFalse($bo->check_rights(TRACKER_USER|TRACKER_ITEM_CREATOR|TRACKER_ITEM_ASSIGNEE, null, $this->tr_id),
			'no rights on a ticket the user may not see');
	}
}
