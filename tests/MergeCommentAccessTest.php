<?php
/**
 * Tracker: merging a ticket's comments into a document respects who may read them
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
 * tracker_merge only merges what the user may read:
 * - a restricted comment only for admins, technicians and assignees of the ticket
 * - nothing at all, not even public comments, of a ticket the user may not read
 *
 * The test sets up its own queue and a ticket created by another account, a test account, with a
 * public and a later restricted comment. The test user is a user of the queue, but no technician
 * or admin; queue 0's users, technicians and admins, which apply to every queue, are emptied for
 * the test. The tracker config is restored afterwards.
 *
 * Also checks the placeholder list offers only placeholders that work as they are.
 */
class MergeCommentAccessTest extends LoggedInTest
{
	use AclFixtureTrait;

	const PLACEHOLDERS = '{{comment/-1/message}}|{{comment/-1/non_restricted/message}}|{{all_comments}}';

	protected $queue;
	protected $creator;
	protected $tr_id;
	protected $had_admin;
	protected $me;
	protected $public;
	protected $restricted;

	protected function setUp() : void
	{
		$this->had_admin = $GLOBALS['egw_info']['user']['apps']['admin'] ?? null;
		unset($GLOBALS['egw_info']['user']['apps']['admin']);
		$this->me = (int)$GLOBALS['egw_info']['user']['account_id'];
		$this->creator = $this->otherAccountId();

		$cats = new Api\Categories(Api\Categories::GLOBAL_ACCOUNT, 'tracker');
		$this->queue = (int)$cats->add(['name' => 'MergeCommentAccessTest', 'parent' => 0, 'access' => 'public',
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
		$users[$this->queue] = [$this->me];
		$this->setConfig('tracker', 'users', $users);
		$this->restrict([]);
		$this->setConfig('tracker', 'enabled_queue_acl_access', false);
		Api\Cache::unsetInstance('tracker', 'staff_cache');

		$this->tr_id = $this->makeTicket();
		$this->public = 'public comment ' . $this->tr_id;
		$this->restricted = 'restricted comment ' . $this->tr_id;
		$this->addComment($this->public, false, time() - 60);
		$this->addComment($this->restricted, true, time());
	}

	protected function tearDown() : void
	{
		if ($this->had_admin !== null) $GLOBALS['egw_info']['user']['apps']['admin'] = $this->had_admin;
		if ($this->tr_id)
		{
			foreach(['egw_tracker', 'egw_tracker_assignee', 'egw_tracker_replies'] as $table)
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

	/**
	 * @param array $restrictions eg. ['creator' => true]
	 */
	protected function restrict(array $restrictions) : void
	{
		$config = Api\Config::read('tracker');
		$all = (array)($config['restrictions'] ?? []);
		$all[$this->queue] = $restrictions;
		$this->setConfig('tracker', 'restrictions', $all);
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
	 * A ticket in the test queue, created by the other account
	 */
	protected function makeTicket() : int
	{
		$bo = new \tracker_bo();
		$bo->init();
		$bo->data = [
			'tr_summary'     => 'MergeCommentAccessTest',
			'tr_tracker'     => $this->queue,
			'tr_status'      => \tracker_bo::STATUS_OPEN,
			'tr_assigned'    => [],
			'tr_description' => 'created by tracker/tests/MergeCommentAccessTest.php',
		];
		$this->assertSame(0, $bo->save(), 'could not create the test ticket');
		$tr_id = (int)$bo->data['tr_id'];
		$GLOBALS['egw']->db->update('egw_tracker', ['tr_creator' => $this->creator],
			['tr_id' => $tr_id], __LINE__, __FILE__, 'tracker');
		return $tr_id;
	}

	protected function addComment(string $message, bool $restricted, int $created) : void
	{
		$GLOBALS['egw']->db->insert('egw_tracker_replies', [
			'tr_id'         => $this->tr_id,
			'reply_creator' => $this->creator,
			'reply_created' => $created,
			'reply_message' => $message,
			'reply_visible' => $restricted ? 1 : 0,
		], false, __LINE__, __FILE__, 'tracker');
	}

	/**
	 * Merge the comment placeholders as the test user
	 *
	 * @return string|false merged text, false if there is nothing to merge
	 */
	protected function merge()
	{
		Api\Cache::unsetInstance('tracker', 'staff_cache');
		$merge = new \tracker_merge();
		$err = '';
		return $merge->merge_string(self::PLACEHOLDERS, [$this->tr_id], $err, 'text/plain', null, 'utf-8');
	}

	public function testUserGetsPublicCommentsButNotRestricted()
	{
		$merged = $this->merge();
		$this->assertStringContainsString($this->public, (string)$merged, 'public comment is merged');
		$this->assertStringNotContainsString($this->restricted, (string)$merged, 'restricted comment is not merged');
	}

	public function testTechnicianGetsRestrictedComments()
	{
		$this->setTechnicians([$this->me]);
		$merged = $this->merge();
		$this->assertStringContainsString($this->restricted, (string)$merged, 'technician gets the restricted comment');
	}

	public function testUnreadableTicketMergesNothing()
	{
		$this->restrict(['creator' => true]);
		$this->assertFalse((new \tracker_bo())->read($this->tr_id), 'the test user may not read the ticket');

		$merged = $this->merge();
		$this->assertStringNotContainsString($this->public, (string)$merged, 'no public comment of an unreadable ticket');
		$this->assertStringNotContainsString($this->restricted, (string)$merged, 'no restricted comment of an unreadable ticket');
	}

	public function testPlaceholderListOffersOnlyWorkingPlaceholders()
	{
		$values = [];
		$list = (new \tracker_merge())->get_placeholder_list();
		array_walk_recursive($list, function($value, $key) use (&$values)
		{
			if ($key === 'value') $values[] = $value;
		});
		foreach($values as $value)
		{
			$this->assertStringNotContainsString('...', $value, "$value has to be completed by the user");
		}
		foreach(['{{comment/-1/message}}', '{{comment/-1/creator/date}}', '{{comment/-1/assigned_to/user}}',
			'{{comment/-1/non_restricted/message}}'] as $placeholder)
		{
			$this->assertContains($placeholder, $values);
		}
		$this->assertNotContains('{{comment/-1/non_restricted/restricted}}', $values,
			'the last public comment is never restricted');
	}
}
