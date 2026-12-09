<?php
/**
 * Tracker: seed data for the browser leak and error scan
 *
 * Gives the ticket list enough rows that it scrolls: open tickets created by the scan's test user in
 * the first queue. Run by api/tests/scan/seed.php in a session of the test user, which provides
 * $scan (the user, the number of rows wanted, titles, and the loop creating the missing rows).
 * Idempotent: only tickets missing from the wanted number are created, nothing is changed or deleted.
 *
 * @link https://www.egroupware.org
 * @package tracker
 * @subpackage tests
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

/** @var object $scan */
(static function(object $scan) : void
{
	$bo = new tracker_bo();
	$queue = (int)key($bo->trackers ?: []);
	if (!$queue) throw new Exception('tracker: no queue to put the tickets in');

	$scan->seed('tracker', $scan->seeded('egw_tracker', 'tr_summary', 'tr_creator'), $scan->rows,
		static function(int $n) use ($bo, $queue, $scan)
		{
			$bo->init();
			$bo->data = [
				'tr_summary'     => $scan->title($n, $scan->words[$n % 10]),
				'tr_tracker'     => $queue,
				'tr_status'      => tracker_bo::STATUS_OPEN,
				'tr_creator'     => $scan->account_id,
				'tr_assigned'    => [],
				'tr_description' => "Seeded for the browser leak scan, ticket $n",
			];
			if (($error = $bo->save()))
			{
				throw new Exception("tracker: can not save ticket $n: $error");
			}
		});
})($scan);
