<?php
/**
 * Tracker - Universal tracker (bugs, feature requests, ...) with voting and bounties
 *
 * @link http://www.egroupware.org
 * @package tracker
 * @author Nathan Gray
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 * @version $Id$
 */

require_once(EGW_INCLUDE_ROOT . '/admin/inc/class.customfields.inc.php');
use EGroupware\Api;

/**
* Customfields class - manages customfields for tracker, with per-queue fields
*
* Tracker's content types are its queues.  A "types" value in tracker's config is neither read nor
* written, as the generic class would prefer it over the queues.
*/
class tracker_customfields extends customfields
{
	public $appname = 'tracker';

	/**
	 * Constructor
	 *
	 */
	function __construct()
	{
		parent::__construct('tracker');

		// the queues, as supplied by tracker_hooks::search_link()
		$this->content_types = (array)Api\Link::get_registry($this->appname, 'default_types');
	}

	/**
	 * Types are the queues, they are not stored in tracker's config
	 */
	function save_repository()
	{
	}
}
