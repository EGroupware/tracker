<?php
/**
 * Tracker: the edit dialog shows, and keeps, current values the user cannot choose
 *
 * @link https://www.egroupware.org
 * @package tracker
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\Tracker;

use EGroupware\Api\LoggedInTest;

require_once realpath(__DIR__ . '/../../api/tests/LoggedInTest.php');

/**
 * tracker_ui::add_current_options() adds a ticket's current queue, category, version, resolution
 * or status as a disabled option where the dialog does not offer it - otherwise the select shows
 * nothing and validation drops or refuses the value on saving. Assignees are only added when
 * they are no staff of the queue at all, as the dialog lists just the first of the staff.
 */
class EditCurrentValuesTest extends LoggedInTest
{
	protected function addCurrentOptions(array $sel_options, array $content, $tracker = 0) : array
	{
		$ui = new \tracker_ui();
		$method = new \ReflectionMethod($ui, 'add_current_options');
		$method->setAccessible(true);
		$method->invokeArgs($ui, [&$sel_options, $content, $tracker]);
		return $sel_options;
	}

	public function testValueNotOfferedIsAddedDisabled()
	{
		$options = $this->addCurrentOptions([
			'tr_tracker' => [1 => 'Queue one'],
			'tr_status'  => [\tracker_bo::STATUS_OPEN => 'Open'],
		], [
			'tr_tracker' => 99999,
			'tr_status'  => \tracker_bo::STATUS_CLOSED,
		]);

		$this->assertSame('Queue one', $options['tr_tracker'][1], 'offered values stay as they are');
		$this->assertTrue($options['tr_tracker'][99999]['disabled']);
		$this->assertSame('99999', $options['tr_tracker'][99999]['value']);
		$this->assertTrue($options['tr_status'][\tracker_bo::STATUS_CLOSED]['disabled']);
		$this->assertNotEmpty($options['tr_status'][\tracker_bo::STATUS_CLOSED]['label']);
	}

	public function testNoValueIsNotAdded()
	{
		$options = $this->addCurrentOptions(['tr_tracker' => [1 => 'Queue one'], 'cat_id' => [5 => 'Bug']],
			['tr_tracker' => 0, 'cat_id' => '']);
		$this->assertSame([1 => 'Queue one'], $options['tr_tracker'], 'queue 0 is no queue');
		$this->assertSame([5 => 'Bug'], $options['cat_id']);
	}

	public function testOfferedValueIsLeftAlone()
	{
		$options = $this->addCurrentOptions(['cat_id' => [5 => 'Bug']], ['cat_id' => 5]);
		$this->assertSame([5 => 'Bug'], $options['cat_id']);
	}

	public function testHistoryStatusLabelsAreNotChanged()
	{
		$statis = [\tracker_bo::STATUS_OPEN => 'Open'];
		$sel_options = ['tr_status' => &$statis];
		$ui = new \tracker_ui();
		$method = new \ReflectionMethod($ui, 'add_current_options');
		$method->setAccessible(true);
		$method->invokeArgs($ui, [&$sel_options, ['tr_status' => \tracker_bo::STATUS_CLOSED], 0]);

		$this->assertArrayHasKey(\tracker_bo::STATUS_CLOSED, $sel_options['tr_status']);
		$this->assertSame([\tracker_bo::STATUS_OPEN => 'Open'], $statis, 'the labels the history uses must not get the option');
	}

	public function testAssigneeNoStaffIsAddedDisabled()
	{
		$options = $this->addCurrentOptions(['tr_assigned' => []], ['tr_assigned' => [999999]]);
		$this->assertTrue($options['tr_assigned'][999999]['disabled']);
	}
}
