<?php
/**
 * Tracker: changes to a ticket are limited to what the ticket's queue offers, whoever saves them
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
 * tracker_bo::save() / check_changes(), for a non-admin who created the ticket:
 * - a changed status or category has to be one the queue offers
 * - newly assigned accounts have to be assignable in the queue
 * - "No notifications" needs its field right
 * - moving a ticket needs the right in the queue it is in, not just the one it goes to
 * System runs (user 0) and callers setting $skip_change_checks (the CSV import) are not checked.
 *
 * The test sets up its own two queues: the test user is a user of both and admin of the second
 * only, the other account a technician of the first. Queue 0's admins and technicians, which
 * apply to every queue, are emptied for the test. The tracker config is restored afterwards.
 */
class ChangeChecksTest extends LoggedInTest
{
	use AclFixtureTrait;

	protected $queue;
	protected $other_queue;
	protected $label;
	protected $technician;
	protected $tr_id;
	protected $had_admin;

	protected function setUp() : void
	{
		$this->had_admin = $GLOBALS['egw_info']['user']['apps']['admin'] ?? null;
		unset($GLOBALS['egw_info']['user']['apps']['admin']);
		$me = (int)$GLOBALS['egw_info']['user']['account_id'];
		$this->technician = $this->otherAccountId();

		$cats = new Api\Categories(Api\Categories::GLOBAL_ACCOUNT, 'tracker');
		$this->queue = (int)$cats->add(['name' => 'ChangeChecksTest A', 'parent' => 0, 'access' => 'public',
			'data' => ['type' => 'tracker']]);
		$this->other_queue = (int)$cats->add(['name' => 'ChangeChecksTest B', 'parent' => 0, 'access' => 'public',
			'data' => ['type' => 'tracker']]);
		$this->label = (int)$cats->add(['name' => 'ChangeChecksTest category', 'parent' => $this->queue,
			'access' => 'public', 'data' => ['type' => 'cat']]);
		$this->assertNotEmpty($this->queue && $this->other_queue && $this->label, 'could not create the test queues');

		$config = Api\Config::read('tracker');
		$admins = (array)($config['admins'] ?? []);
		$admins[0] = [];
		$admins[$this->other_queue] = [$me];
		$this->setConfig('tracker', 'admins', $admins);
		$technicians = (array)($config['technicians'] ?? []);
		$technicians[0] = [];
		$technicians[$this->queue] = [$this->technician];
		$this->setConfig('tracker', 'technicians', $technicians);
		$users = (array)($config['users'] ?? []);
		$users[$this->queue] = $users[$this->other_queue] = [$me];
		$this->setConfig('tracker', 'users', $users);
		Api\Cache::unsetInstance('tracker', 'staff_cache');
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
		$cats = new Api\Categories(Api\Categories::GLOBAL_ACCOUNT, 'tracker');
		foreach([$this->label, $this->queue, $this->other_queue] as $cat_id)
		{
			if ($cat_id) $cats->delete($cat_id);
		}
	}

	/**
	 * A ticket in the first queue, created by the test user and assigned to nobody
	 */
	protected function makeTicket() : int
	{
		$bo = new \tracker_bo();
		$bo->init();
		$bo->data = [
			'tr_summary'     => 'ChangeChecksTest',
			'tr_tracker'     => $this->queue,
			'tr_status'      => \tracker_bo::STATUS_OPEN,
			'tr_creator'     => $GLOBALS['egw_info']['user']['account_id'],
			'tr_assigned'    => [],
			'tr_description' => 'created by tracker/tests/ChangeChecksTest.php',
		];
		$this->assertSame(0, $bo->save(), 'could not create the test ticket');
		return $this->tr_id = (int)$bo->data['tr_id'];
	}

	/**
	 * Change the ticket, return what save() returned
	 */
	protected function change(array $changes, ?\tracker_bo $bo = null)
	{
		$bo = $bo ?? new \tracker_bo();
		$bo->read($this->tr_id);
		foreach($changes as $name => $value) $bo->data[$name] = $value;
		return $bo->save();
	}

	protected function stored(string $field)
	{
		return $GLOBALS['egw']->db->select('egw_tracker', $field, ['tr_id' => $this->tr_id],
			__LINE__, __FILE__, false, '', 'tracker')->fetchColumn();
	}

	public function testStatusMustBeOneTheQueueOffers()
	{
		$this->makeTicket();
		$this->assertSame('tr_status', $this->change(['tr_status' => 99999]));
		$this->assertEquals(\tracker_bo::STATUS_OPEN, $this->stored('tr_status'));

		$this->assertSame(0, $this->change(['tr_status' => \tracker_bo::STATUS_CLOSED]), 'an offered status still saves');
	}

	public function testCategoryMustBeOneTheQueueOffers()
	{
		$this->makeTicket();
		$before = $this->stored('cat_id');
		$this->assertSame('cat_id', $this->change(['cat_id' => 99999]));
		$this->assertEquals($before, $this->stored('cat_id'));

		$this->assertSame(0, $this->change(['cat_id' => $this->label]), 'a category of the queue still saves');
		$this->assertEquals($this->label, $this->stored('cat_id'));
	}

	public function testOnlyAssignableAccountsCanBeAssigned()
	{
		$this->makeTicket();
		$this->assertSame('tr_assigned', $this->change(['tr_assigned' => [999999]]));

		$this->assertSame(0, $this->change(['tr_assigned' => [$this->technician]]), 'a technician of the queue can be assigned');
		$assigned = [];
		foreach($GLOBALS['egw']->db->select('egw_tracker_assignee', 'tr_assigned', ['tr_id' => $this->tr_id],
			__LINE__, __FILE__, false, '', 'tracker') as $row)
		{
			$assigned[] = (int)$row['tr_assigned'];
		}
		$this->assertEquals([$this->technician], $assigned);
	}

	public function testNoNotificationsNeedsItsRight()
	{
		$this->makeTicket();
		$this->assertSame('no_notifications', $this->change(['tr_summary' => 'changed', 'no_notifications' => true]),
			'a creator who is neither assignee, technician nor admin of the queue has no right to it');
		$this->assertSame('ChangeChecksTest', $this->stored('tr_summary'));

		$this->assertSame(0, $this->change(['tr_summary' => 'changed']), 'the change itself is allowed');
	}

	/**
	 * The test user is admin of the second queue only: that must not let them pull a ticket out
	 * of the first, where they are just its creator
	 */
	public function testMovingNeedsTheRightInTheOldQueue()
	{
		$this->makeTicket();
		$this->assertSame('tr_tracker', $this->change(['tr_tracker' => $this->other_queue]));
		$this->assertEquals($this->queue, $this->stored('tr_tracker'));
	}

	public function testImportAndSystemRunsAreNotChecked()
	{
		$this->makeTicket();
		$import = new \tracker_bo();
		$import->skip_change_checks = true;
		$this->assertSame(0, $this->change(['tr_status' => 99999], $import), 'the CSV import is not checked');

		$system = new \tracker_bo();
		$system->user = 0;
		$this->assertSame(0, $this->change(['tr_status' => 99998], $system), 'a system run (user 0) is not checked');
	}
}
