<?php
/**
 * Tracker - Universal tracker (bugs, feature requests, ...) with voting and bounties
 *
 * @link http://www.egroupware.org
 * @author Ralf Becker <RalfBecker-AT-outdoor-training.de>
 * @package tracker
 * @copyright (c) 2006-16 by Ralf Becker <RalfBecker-AT-outdoor-training.de>
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 * @version $Id$
 */

use EGroupware\Api;
use EGroupware\Api\Cache;
use EGroupware\Api\Link;
use EGroupware\Api\Acl;
use EGroupware\Api\Vfs;
use EGroupware\Mail\Ui;

/**
 * Some constants for the check_rights function
 */
define('TRACKER_ADMIN',1);
define('TRACKER_TECHNICIAN',2);
define('TRACKER_USER',4);		// non-anonymous user with tracker-rights
define('TRACKER_EVERYBODY',8);	// everyone incl. anonymous user
define('TRACKER_ITEM_CREATOR',16);
define('TRACKER_ITEM_ASSIGNEE',32);
define('TRACKER_ITEM_NEW',64);
define('TRACKER_ITEM_GROUP',128);

/**
 * Business Object of the tracker
 */
class tracker_bo extends tracker_so
{
	/**
	 * Timestamps which need to be converted to user-time and back
	 *
	 * @var array
	 */
	var $timestamps = array('tr_created', 'tr_modified', 'tr_closed', 'reply_created', 'tr_startdate', 'tr_duedate', 'esc_start');
	/**
	 * Current user
	 *
	 * @var int;
	 */
	var $user;

	/**
	 * Existing trackers (stored as app-global cats with cat_data='tracker')
	 *
	 * @var array
	 */
	var $trackers;
	/**
	 * Existing priorities
	 *
	 * @var array
	 */
	static $stock_priorities = array(
		1 => '1 - lowest',
		2 => '2',
		3 => '3',
		4 => '4',
		5 => '5 - medium',
		6 => '6',
		7 => '7',
		8 => '8',
		9 => '9 - highest',
	);
	/**
	 * Priorities by tracker or key=0 for all trackers
	 *
	 * Not set trackers use the key=0 or if that's not set the stock priorities
	 *
	 * @var array
	 */
	protected $priorities;

	/**
	 * Stati used by all trackers
	 *
	 * @var array
	 */
	static $stati = array(
		self::STATUS_OPEN    => 'Open(status)',
		self::STATUS_CLOSED  => 'Closed',
		self::STATUS_DELETED => 'Deleted',
		self::STATUS_PENDING => 'Pending',
	);
	/**
	 * Resolutions used by all trackers historically
	 *
	 * Kept around for history display, but no longer used
	 * @var array
	 */
	static $resolutions = array(
		'n' => 'None',
		'a' => 'Accepted',
		'd' => 'Duplicate',
		'f' => 'Fixed',
		'i' => 'Invalid',
		'I' => 'Info only',
		'l' => 'Later',
		'o' => 'Out of date',
		'p' => 'Postponed',
		'O' => 'Outsourced',
		'r' => 'Rejected',
		'R' => 'Remind',
		'w' => 'Wont fix',
		'W' => 'Works for me',
	);
	/**
	 * Technicians by tracker or key=0 for all trackers
	 *
	 * @var array
	 */
	var $technicians;
	/**
	 * Admins by tracker or key=0 for all trackers
	 *
	 * @var array
	 */
	var $admins;
	/**
	 * Users by tracker or key=0 for all trackers
	 *
	 * @var array
	 */
	var $users;
	/**
	 * ACL for the fields of the tracker
	 *
	 * field-name is the key with values or'ed together from the TRACKER_ constants
	 *
	 * @var array
	 */
	var $field_acl;
	/**
	 * Restricions settings (tracker specific, keys: group, creator)
	 *
	 * @var array
	 */
	var $restrictions;
	/**
	 * Enabled the Acl queue access?
	 *
	 * @var boolean
	 */
	var $enabled_queue_acl_access = false;
	/**
	 * Mailhandler settings (tracker unspecific)
	 *  Keys:
	 *   interval
	 *   address
	 *   server
	 *   servertype
	 *   serverport
	 *   folder
	 *   username
	 *   password
	 *   delete_from_server (true/false)
	 *   default_tracker (<empty>=reject new tickets|TrackerID)
	 *   unrecognized_mails (ignore/delete/forward/default)
	 *   unrec_reply (0=Creator/1=Nobody)
	 *   unrec_mail (<empty>=ignore|UID)
	 *   forward_to
	 *   auto_reply (0=Never/1=New/2=Always)
	 *   reply_unknown (1=Yes/0=No)
	 *   reply_text (text message)
	 *   bounces (ignore/delete/forward)
	 *   autoreplies (ignore/delete/forward/process)
	 *
	 * @var array
	 */
	var $mailhandling = array();
	/**
	 * Supported server types for mail handling as an array of arrays with spec => descr
	 *
	 * @var array
	 */
	var $mailservertypes = array(
		0 => array('imap/notls', 'Standard IMAP'),
		1 => array('imap/tls', 'IMAP, TLS secured'),
		2 => array('imap/ssl', 'IMAP, SSL secured'),
		3 => array('pop3', 'POP3'),
	);

	/**
	 * how to handle mailheaderinfo, provided as an array of arrays with spec => descr
	 *
	 * @var array
	 */
	var $mailheaderhandling = array(
		0 => array('noinfo', 'no, no additional Mailheader to description and comments'),
		1 => array('infotodesc', 'yes, add Mailheader to description'),
		2 => array('infotocomment', 'yes, add Mailheader to comments'),
		3 => array('infotoboth', 'yes, add Mailheader to both (description and comments)'),
	);

	/**
	 * Translates field / acl-names to labels
	 *
	 * @var array
	 */
	var $field2label = array(
		'tr_summary'     => 'Summary',
		'tr_tracker'     => 'Tracker',
		'cat_id'         => 'Category',
		'tr_version'     => 'Version',
		'tr_status'      => 'Status',
		'tr_description' => 'Description',
		'tr_assigned'    => 'Assigned to',
		'tr_private'     => 'Private',
//		'tr_budget'      => 'Budget',
		'tr_resolution'  => 'Resolution',
		'tr_completion'  => 'Completed',
		'tr_priority'    => 'Priority',
		'tr_startdate'   => 'Start date',
		'tr_duedate'     => 'Due date',
		'tr_closed'      => 'Closed',
		'tr_creator'     => 'Created by',
		'tr_created'     => 'Created on',
		'tr_group'		 => 'Group',
		'tr_cc'			 => 'CC',
		// pseudo fields used in edit
		'link_to'        => 'Attachments & Links',
		'canned_response' => 'Canned response',
		'reply_message'  => 'Add comment',
		'edit_own_reply' => 'Edit own comments',
		'edit_reply'     => 'Edit others comments',
		'add'            => 'Add',
		'vote'           => 'Vote for it!',
		'no_notifications'	=> 'No notifications',
		'bounty'         => 'Set bounty',
		'num_replies'    => 'Number of replies',
		'customfields'   => 'Custom fields',
	);
	/**
	 * Translate field-name to 2-char history status
	 *
	 * @var array
	 */
	var $field2history = array(
		'tr_summary'     => 'Su',
		'tr_tracker'     => 'Tr',
		'cat_id'         => 'Ca',
		'tr_version'     => 'Ve',
		'tr_status'      => 'St',
		'tr_description' => 'De',
		'tr_creator'     => 'Cr',
		'tr_assigned'    => 'As',
		'tr_private'     => 'pr',
//		'tr_budget'      => 'Bu',
		'tr_completion'  => 'Co',
		'tr_priority'    => 'Pr',
		'tr_startdate'   => 'tr_startdate',
		'tr_duedate'     => 'tr_duedate',
		'tr_closed'      => 'Cl',
		'tr_resolution'  => 'Re',
		'tr_cc'			 => 'Cc',
		'tr_group'		 => 'Gr',
		// no need to track number of replies, as replies are versioned
		//'num_replies'    => 'Nr',
/* the following bounty-stati are only for reference
		'bounty-set'     => 'bo',
		'bounty-deleted' => 'xb',
		'bounty-confirmed'=> 'Bo',
*/
		// all custom fields together
		'customfields'	=> '#c',
	);
	/**
	 * Allow to assign tracker items to groups:  0=no; 1=yes, display groups+users; 2=yes, display users+groups
	 *
	 * @var int
	 */
	var $allow_assign_groups=1;
	/**
	 * Allow to vote on tracker items
	 *
	 * @var boolean
	 */
	var $allow_voting=true;
	/**
	 * How many days to mark a not responded item overdue
	 *
	 * @var int
	 */
	var $overdue_days=14;
	/**
	 * How many days to mark a pending item closed
	 *
	 * @var int
	 */
	var $pending_close_days=7;
	/**
	 * Permit html editing on details and comments
	 */
	var $htmledit = false;
	var $all_cats;
	var $historylog;

	/**
	 * config var for color code
	 * @var string
	 */
	var $enabled_color_code_for = '';

	/**
	 * Instance of the tracker_tracking object
	 *
	 * @var tracker_tracking
	 */
	var $tracking;
	/**
	 * Names of all config vars
	 *
	 * @var array
	 */
	var $config_names = array(
		'technicians', 'admins', 'users', 'notification', 'projects', 'priorities', 'default_priority', 'restrictions',
		'user_category_preference', 'default_group',    // tracker specific
		'field_acl', 'allow_assign_groups', 'allow_voting', 'overdue_days', 'pending_close_days', 'htmledit',
		'create_new_as_private', 'allow_assign_users', 'allow_infolog', 'allow_restricted_comments', 'mailhandling',
		'enabled_color_code_for', 'default_tracker',   // tracker unspecific
		'allow_bounties', 'currency', 'enabled_queue_acl_access', 'exclude_app_on_timesheetcreation', 'show_dates',
		'comment_reopens'
	);
	/**
	 * Notification settings (tracker specific, keys: sender, link, copy, lang)
	 *
	 * @var array
	 */
	var $notification;
	/**
	 * Allow bounties to be set on tracker items
	 *
	 * @var string
	 */
	var $allow_bounties = false;
	/**
	 * @var int|null default tracker of current user
	 */
	var $default_tracker;
	var $show_dates;
	/**
	 * Currency used by the bounties
	 *
	 * @var string
	 */
	var $currency = 'Euro';
	/**
	 * Filters to manage advanced logical statis
	 */
	var $filters = array(
		'closed'				=> '&#9830; Closed',
		'not-closed'				=> '&#9830; Not closed',
		'not-closed-or-pending' => '&#9830; Not closed or pending',
		'own-not-closed'			=> '&#9830; Own not closed',
		'ownorassigned-not-closed'		=> '&#9830; Own or assigned not closed',
		'without-reply-not-closed' 		=> '&#9830; Without reply not closed',
		'own-without-reply-not-closed' 		=> '&#9830; Own without reply not closed',
		'without-30-days-reply-not-closed'	=> '&#9830; Without 30 days reply not closed',
	);

	/**
	 * Filter for search limiting the date-range
	 *
	 * @var array
	 */
	var $date_filters = array(      // Start: year,month,day,week, End: year,month,day,week
		'Overdue'     => false,
		'Today'       => array(0,0,0,0,  0,0,1,0),
		'Yesterday'   => array(0,0,-1,0, 0,0,0,0),
		'This week'   => array(0,0,0,0,  0,0,0,1),
		'Last week'   => array(0,0,0,-1, 0,0,0,0),
		'This month'  => array(0,0,0,0,  0,1,0,0),
		'Last month'  => array(0,-1,0,0, 0,0,0,0),
		'Last 3 months' => array(0,-3,0,0, 0,0,0,0),
		'This quarter'=> array(0,0,0,0,  0,0,0,0),	// Just a marker, needs special handling
		'Last quarter'=> array(0,-4,0,0, 0,-4,0,0),	// Just a marker
		'This year'   => array(0,0,0,0,  1,0,0,0),
		'Last year'   => array(-1,0,0,0, 0,0,0,0),
		'2 years ago' => array(-2,0,0,0, -1,0,0,0),
		'3 years ago' => array(-3,0,0,0, -2,0,0,0),
	);



	/**
	 * Constructor
	 */
	function __construct()
	{
		parent::__construct();

		$this->user = $GLOBALS['egw_info']['user']['account_id'];
		$this->today = mktime(0,0,0,date('m',$this->now),date('d',$this->now),date('Y',$this->now));

		// read the tracker-configuration
		$this->load_config();

		$this->trackers = $this->get_tracker_labels();

		// Make sure default_tracker is valid & user has access to it
		if($this->default_tracker && !in_array($this->default_tracker, array_keys($this->trackers)))
		{
			$this->default_tracker = key($this->trackers);
		}
	}

	/**
	 * initializes data with the content of key
	 *
	 * Reimplemented to set some defaults
	 *
	 * @param array $keys = array() array with keys in form internalName => value
	 * @return array internal data after init
	 */
	function init($keys=array())
	{
		parent::init($keys);
		if (isset($keys['tr_tracker'])&&!empty($keys['tr_tracker'])) $this->data['tr_tracker']=$keys['tr_tracker'];
		if (is_array($this->trackers)&&(!isset($this->data['tr_tracker'])||empty($this->data['tr_tracker'])))	// init is called from Api\Storage\Base::__construct(), where $this->trackers is NOT set
		{
			$this->data['tr_tracker'] = $this->default_tracker ?: key($this->trackers);    // Need some tracker so creator rights are correct
		}
		$this->data['tr_creator'] = $GLOBALS['egw_info']['user']['account_id'];
		$this->data['tr_private'] = $this->create_new_as_private ?? null;
		// set default resolution
		$this->get_tracker_labels('resolution', $this->data['tr_tracker'] ?? null, $this->data['tr_resolution']);

		// set default priority
		$default_priority = null;
		$this->get_tracker_priorities($this->data['tr_tracker'] ?? null, $this->data['cat_id'] ?? null, true, $default_priority);
		$this->data['tr_priority'] = $default_priority;

		// Set default category
		if(empty($this->data['cat_id']))
		{
			$default_category = null;
			$this->get_tracker_labels('cat', $this->data['tr_tracker'] ?? null, $default_category);
			$this->data['cat_id'] = $default_category;
		}

		// Set group to default or preference if no queue default
		$this->data['tr_group'] = (isset($this->data['tr_tracker']) ? $this->default_group[$this->data['tr_tracker']] : null) ??
			$this->default_group[0] ?? $GLOBALS['egw_info']['user']['account_primary_group'];

		$this->data_merge($keys);

		return $this->data;
	}

	/**
	 * Changes the data from the db-format to your work-format
	 *
	 * @param array $data if given works on that array and returns result, else works on internal data-array
	 * @return array with changed data
	 */
	function db2data($data=null)
	{
		if (($intern = !is_array($data)))
 		{
 			$data =& $this->data;
 		}
		if (isset($data['replies']) && is_array($data['replies']))
		{
			foreach($data['replies'] as &$reply)
			{
				if(is_array($reply))
				{
					$reply['reply_servertime'] = $reply['reply_created'];
					$reply['reply_created'] = Api\DateTime::server2user($reply['reply_created'], $this->timestamp_type);
				}
			}
		}
		// check if item is overdue
		$data['overdue'] = false;
		if ($this->overdue_days > 0)
		{
			$modified = $data['tr_modified'] ?? $data['tr_created'] ?? null;
			$limit = $this->now - $this->overdue_days * 24*60*60;
			$data['overdue'] = !in_array($data['tr_status'] ?? null, $this->get_tracker_stati(null,true)) && 	// only open items can be overdue
				(empty($data['tr_modified']) || $data['tr_modifier'] == $data['tr_creator']) && $modified < $limit;

		}

		// Consider due date independent of overdue days
		$data['overdue'] |= (!empty($data['tr_duedate']) && $this->now > $data['tr_duedate'] && !in_array($data['tr_status'], $this->get_tracker_stati(null,true)));

		// Keep a copy of the timestamps in server time, so notifications can change them for each user
		foreach($this->timestamps as $field)
		{
			if (isset($data[$field])) $data[$field . '_servertime'] = $data[$field];
		}

		// will run all regular timestamps ($this->timestamps) trough Api\DateTime::server2user()
		return parent::db2data($intern ? null : $data);	// important to use null, if $intern!
	}

	/**
	 * Changes the data from your work-format to the db-format
	 *
	 * @param array $data if given works on that array and returns result, else works on internal data-array
	 * @return array with changed data
	 */
	function data2db($data=null)
	{
		if (($intern = !is_array($data)))
		{
			$data = &$this->data;
		}
		if (isset($data['tr_completion']) && substr($data['tr_completion'],-1) === '%') $data['tr_completion'] = (int) round(substr($data['tr_completion'],0,-1));

		// will run all regular timestamps ($this->timestamps) through Api\DateTime::user2server()
		return parent::data2db($intern ? null : $data);	// important to use null, if $intern!
	}

	/**
	 * Read a tracker item
	 *
	 * Reimplemented to store the old status, and to only return tickets the user may see:
	 * not private ones of others (deny_private()) and none the queue hides (deny_queue())
	 *
	 * @param array $keys array with keys in form internalName => value, may be a scalar value if only one key
	 * @param string|array $extra_cols string or array of strings to be added to the SELECT, eg. "count(*) as num"
	 * @param string $join sql to do a join, added as is after the table-name, eg. ", table2 WHERE x=y" or
	 * @param int $user = null for which user to check, default current user
	 * @param boolean $read_replies true: read replies, false: only set num_replies
	 * @return array|boolean data if row could be retrived and the user may see it, else False
	*/
	function read($keys,$extra_cols='',$join='',$user=null, $read_replies=false)
	{
		if (($ret = parent::read($keys, $extra_cols, $join)))
		{
			// read_extras need to know if $user is admin and/or technician of queue of ticket
			$ret = $this->read_extra($this->is_admin($this->data['tr_tracker'], $user),
				$this->is_technician($this->data['tr_tracker'], $user), $user, $read_replies);

			$this->data['old_status'] = $this->data['tr_status'];

			if ($this->deny_private() || $this->deny_queue(null, $user)) $ret = $this->data = false;
		}
		return $ret;
	}

	/**
	 * Skip check_changes(), for a caller that sets values it vouches for itself
	 *
	 * Set by the CSV import, which takes its values from an import definition.
	 *
	 * @var bool
	 */
	public $skip_change_checks = false;

	/**
	 * Check the changes to an existing ticket that the field rights do not cover
	 *
	 * The field rights (readonlys_from_acl()) are evaluated on the new data, as the edit dialog
	 * shows the fields of the queue a ticket is moved to.  On top of them:
	 * - moving a ticket to another queue needs the right to do so in the queue it is in, and
	 *   the new queue has to be one of the user's queues
	 * - a changed category, version, resolution or status has to be one the ticket's queue offers,
	 *   and newly assigned accounts have to be assignable in it - what the edit dialog offers
	 * - "No notifications" needs its field right
	 *
	 * System runs (user 0: escalations, closing pending tickets, the mail handler for unknown
	 * senders), EGroupware admins and callers setting $skip_change_checks are not checked.
	 *
	 * @param array $old stored ticket
	 * @param string[] $changed changed fields
	 * @return string|null name of the first field changed without being allowed to, or null
	 */
	protected function check_changes(array $old, array $changed) : ?string
	{
		if ($this->user === 0 || $this->skip_change_checks || !empty($GLOBALS['egw_info']['user']['apps']['admin']))
		{
			return null;
		}
		$tracker = $this->data['tr_tracker'];
		if (in_array('tr_tracker', $changed) &&
			(!$this->check_rights($this->field_acl['tr_tracker'], null, $old, null, 'tr_tracker') ||
				!isset($this->get_tracker_labels('tracker')[$tracker])))
		{
			return 'tr_tracker';
		}
		$offered = [
			'cat_id'        => fn() => $this->get_tracker_labels('cat', $tracker),
			'tr_version'    => fn() => $this->get_tracker_labels('version', $tracker),
			'tr_resolution' => fn() => $this->get_tracker_labels('resolution', $tracker),
			'tr_status'     => fn() => $this->get_tracker_stati($tracker),
		];
		foreach($offered as $field => $options)
		{
			if (in_array($field, $changed) && !empty($this->data[$field]) &&
				!array_key_exists($this->data[$field], $options()))
			{
				return $field;
			}
		}
		if (in_array('tr_assigned', $changed) &&
			($added = array_diff(array_map('strval', (array)$this->data['tr_assigned']), array_map('strval', (array)$old['tr_assigned']))))
		{
			$staff = array_map('strval', array_keys($this->get_staff($tracker, $this->allow_assign_groups,
				$this->allow_assign_users ? 'usersANDtechnicians' : 'technicians')));
			if (array_diff($added, $staff))
			{
				return 'tr_assigned';
			}
		}
		if (!empty($this->data['no_notifications']) &&
			!$this->check_rights($this->field_acl['no_notifications'], null, null, null, 'no_notifications'))
		{
			return 'no_notifications';
		}
		return null;
	}

	/**
	 * saves the content of data to the db
	 *
	 * @param array $keys if given $keys are copied to data before saveing => allows a save as
	 * @param array $autoreply when called from the mailhandler, contains data for the autoreply
	 * (only for forwarding to tracling)
	 * @return int 0 on success and errno != 0 else
	 */
	function save($keys=null, $autoreply=null)
	{
		$update_type = 'update';
		if ($keys) $this->data_merge($keys);

		if (!$this->data['tr_id'])	// new entry
		{
			$update_type = 'add';
			$this->data['tr_created'] = (isset($this->data['tr_created'])&&!empty($this->data['tr_created'])?$this->data['tr_created']:$this->now);
			$this->data['tr_creator'] = $this->data['tr_creator'] ? $this->data['tr_creator'] : $this->user;
			$this->data['tr_version'] = $this->data['tr_version'] ? $this->data['tr_version'] : $GLOBALS['egw_info']['user']['preferences']['tracker']['default_version'];
			$this->data['tr_status'] = $this->data['tr_status'] ? $this->data['tr_status'] : self::STATUS_OPEN;

			if (!$this->data['tr_resolution'])	// if no resolution set, ask labels for resolution default
			{
				$this->get_tracker_labels('resolution', $this->data['tr_tracker'], $this->data['tr_resolution']);
			}
			$this->data['tr_seen'] = serialize(array($this->user));

			if (!$this->data['tr_group'])
			{
				$this->data['tr_group'] = $GLOBALS['egw']->accounts->data['account_primary_group'];
			}

			if ($this->data['cat_id'] && !$this->data['tr_assigned'])
			{
				$this->autoassign();
			}
		}
		else
		{
			// check if we have a real modification
			// read the old record
			$new =& $this->data;
			unset($this->data);
			$this->read($new['tr_id']);
			$old =& $this->data;
			unset($this->data);
			$this->data =& $new;

			if (!is_object($this->tracking)) $this->tracking = new tracker_tracking($this);
			$changed = $this->tracking->changed_fields($new, $old);
			// Avoid saving the entry when the same entry has been opened and modified by someone else
			if (is_array($changed) && $new['tr_modified'] != $old['tr_modified']) return 'tr_modified';
			//error_log(__METHOD__.__LINE__.' ReplyMessage:'.$this->data['reply_message'].' Mode:'.$this->data['tr_edit_mode'].' Config:'.$this->htmledit);
			$testReply = $this->data['reply_message'];
			if ($this->htmledit && isset($this->data['reply_message']) && !empty($this->data['reply_message']))
			{
				$testReply = trim(Api\Mail\Html::convertHTMLToText(Api\Html::purify($this->data['reply_message']), false, true, true));
			}
			//error_log(__METHOD__.__LINE__.' TestReplyMessage:'.$testReply);
			if (!$changed && !((isset($this->data['reply_message']) && !empty($this->data['reply_message']) && !empty($testReply)) ||
				(isset($this->data['canned_response']) && !empty($this->data['canned_response']))))
			{
				//error_log(__METHOD__.__LINE__."  no change --> no save needed");
				return false;
			}
			// Check for modifying field without access
			$readonlys = $this->readonlys_from_acl();
			foreach($changed as $field)
			{
				if ($readonlys[$field])
				{
					//error_log(__METHOD__.__LINE__.' Field:'.$field.'->'.array2string($readonlys).function_backtrace());
					return $field;
				}
			}
			// changes the field rights above do not cover
			if (($field = $this->check_changes($old, (array)$changed)))
			{
				return $field;
			}

			// Auto-assign if category changed & noone assigned
			if ($this->data['cat_id'] && $this->data['cat_id'] != $old['cat_id'] && !$this->data['tr_assigned'])
			{
				$this->autoassign();
			}

			// Changes mark the ticket unseen for everbody but the current
			// user if the ticket wasn't closed at the same time
			if (!in_array($this->data['tr_status'],$this->get_tracker_stati(null, true)))
			{
				$seen = array();
				$this->data['tr_seen'] = unserialize($this->data['tr_seen']);

				// This only matters if no other changes have been made
				if($this->data['reply_visible'] && empty($changed))
				{
					// Keep those that can't see the comment
					$seen = array_intersect($this->data['tr_seen'], array_keys(array_diff(
						$this->get_staff($this->data['tracker_id'], 2, 'users'),
						$this->get_staff($this->data['tracker_id'], 2, 'technicians')
					)));
				}
				$seen[] = $this->user;
				$this->data['tr_seen'] = serialize($seen);
			}
			$this->data['tr_modified'] = $this->now;
			$this->data['tr_modifier'] = $this->user;
			$changed[] = 'tr_modified';

			// set close-date if status is closed and not yet set
			if (in_array($this->data['tr_status'],array_keys($this->get_tracker_stati(null, true))) &&
				is_null($this->data['tr_closed']))
			{
				$this->data['tr_closed'] = $this->now;
				$changed[] = 'tr_closed';
			}
			// unset closed date, if item is re-opend
			if (!in_array($this->data['tr_status'],array_keys($this->get_tracker_stati(null, true))) &&
				!is_null($this->data['tr_closed']))
			{
				$this->data['tr_closed'] = null;
				$changed[] = 'tr_closed';
			}
			if (($this->data['reply_message'] && !empty($testReply)) || $this->data['canned_response'])
			{
				if ($this->data['canned_response'])
				{
					$this->data['reply_message'] = $this->get_canned_response($this->data['canned_response']).
						($this->data['reply_message'] ? "\n\n".$this->data['reply_message'] : '');
				}
				$this->data['reply_created'] = (isset($this->data['reply_created'])&&!empty($this->data['reply_created'])?$this->data['reply_created']:$this->now);
				$this->data['reply_creator'] = $this->user;

				// replies set status pending back to open
				if (($this->data['old_status'] == self::STATUS_PENDING && $this->data['old_status'] == $this->data['tr_status']) ||
					(($this->comment_reopens || !property_exists($this, 'comment_reopens')) && $this->is_closed_status($this->data['old_status']) && $this->data['old_status'] == $this->data['tr_status']))
				{
					$this->data['tr_status'] = self::STATUS_OPEN;
				}
			}
			else
			{
				if (isset($this->data['reply_message'])) unset($this->data['reply_message']);
				if (isset($this->data['canned_response'])) unset($this->data['canned_response']);
			}

			// Reset escalation flags on variable fields (comment, modified, etc.)
			$esc = new tracker_escalations();
			$esc->reset($this->data, $changed);
		}
		if (!($err = parent::save()))
		{
			// try to resolve inline images which are not already resolved by mail_integration,
			// like images from mailhandling or comments.
			$replaced = false;
			foreach((array)$this->data['link_to']['to_id'] as $link)
			{
				if (is_array($link) && !empty($link['id']['cid']))
				{
					$link_callback = function($cid) use($link) {
						if ($link['id']['cid'] == $cid)
						{
							return Api\Egw::link(Api\Vfs::download_url(Api\Link::vfs_path('tracker', $this->data['tr_id'], Api\Vfs::basename($link['id']['name']))));
						}
						else
						{
							return "cid:".$cid;
						}
					};
					foreach(array('src','url','background') as $type)
					{
						$this->data['tr_description'] = Ui::resolve_inline_image_byType($this->data['tr_description'], null, null, null, $type, $link_callback);
						$this->data['reply_message'] = Ui::resolve_inline_image_byType($this->data['reply_message'], null, null, null, $type, $link_callback);
					}
					$replaced = true;
				}
			}
			if ($replaced)
			{
				$this->update (array(
				'tr_description' => $this->data['tr_description'],
				'reply_message' => $this->data['reply_message']
				));
			}

			// create (and remove) links in custom fields
			Api\Storage\Customfields::update_links('tracker',$this->data,$old,'tr_id');

			// so other apps can update eg. their titles and the cached title gets unset
			Link::notify_update('tracker',$this->data['tr_id'],$this->data, $update_type);

			if (!is_object($this->tracking))
			{
				$this->tracking = new tracker_tracking($this);
			}
			if($this->prefs['notify_own_modification'])
			{
				$this->tracking->notify_current_user = true;
			}
			$this->tracking->html_content_allow = true;
			$notification_copy = $this->notification[$this->data['tr_tracker']]['copy'] ?: $this->notification[0]['copy'];
			$no_notification = !empty($autoreply['reply_text']) && !$notification_copy ? !$old : !empty($this->data['no_notifications']);
			if (!$this->tracking->track($this->data,$old,$this->user,null,null,$no_notification))
			{
				return $err == 0 && empty($this->tracking->errors) || !is_array($this->tracking->errors)?
					0:implode(', ',$this->tracking->errors);
			}
			if ($autoreply)
			{
				$this->tracking->autoreply($this->data,$autoreply,$old);
			}
		}
		return $err;
	}

	/**
	 * Get a list of all groups
	 *
	 * @param boolean $primary = false, when not ACL to change the group, return primary group only on new tickets
	 * @return array with gid => group-name pairs
	 */
	function &get_groups($primary=false)
	{
		static $groups = null;
		static $primary_group = null;

		if($primary)
		{
			if (isset($primary_group))
			{
				return $primary_group;
			}
		}
		else
		{
			if(isset($groups))
			{
				return $groups;
			}
		}

		$group_list = $GLOBALS['egw']->accounts->search(array('type' => 'groups', 'order' => 'account_lid', 'sort' => 'ASC'));
		foreach($group_list as $gid)
		{
			$groups[$gid['account_id']] = $gid['account_lid'];
		}
		$primary_group[$GLOBALS['egw']->accounts->data['account_primary_group']] = $groups[$GLOBALS['egw']->accounts->data['account_primary_group']] ?? null;

		if ($primary)
		{
			return $primary_group;
		}
		return $groups;
	}

	/**
	 * Get the staff (technicians or admins) of a tracker
	 *
	 * @param int $tracker tracker-id or 0, 0 = staff of all trackers!
	 * @param int $return_groups = 2 0=users, 1=groups+users, 2=users+groups
	 * @param string $what = 'technicians' technicians=technicians (incl. admins), admins=only admins, users=only users
	 * @return array with uid => user-name pairs
	 */
	function &get_staff($tracker,$return_groups=2,$what='technicians')
	{
		// staff(-cache) depends on the users account_display preference
		$account_display = $GLOBALS['egw_info']['user']['preferences']['common']['account_display'] ?? 'all';
		//Cache::unsetInstance('tracker', 'staff_cache');
		if (empty($staff_cache = Cache::getInstance('tracker', 'staff_cache')) ||
			!isset($staff_cache[$account_display]))
		{
			if (!isset($staff_cache) || isset($staff_cache[0]))
			{
				$staff_cache = [];
			}
			$staff_cache[$account_display] = $this->_get_staff();
			Cache::setInstance('tracker', 'staff_cache', $staff_cache, 86400);
		}
		$staff_cache = $staff_cache[$account_display];

		if(is_array($tracker))
		{
			array_unshift($tracker, 0);
		}
		else
		{
			$tracker = array(0, $tracker);
		}

		$users = array();
		$groups = array();
		foreach ((array)$tracker as $track)
		{
			foreach($return_groups == 0 ? ['users'] : ['users', 'groups'] as $who)
			{
				if(isset($staff_cache[$track]) && isset($staff_cache[$track][$who]) &&
					isset($staff_cache[$track][$who][$what]))
				{
					//echo "from cache"; _debug_array($staff_cache[$tracker][$return_groups][$what]);
					$$who = $$who + $staff_cache[$track][$who][$what];
				}
			}
		}

		if($return_groups == 0)
		{
			return $users;
		}

		// groups or users first
		$staff_sorted = ($this->allow_assign_groups == 1 ? $groups : $users) +
			($this->allow_assign_groups == 1 ? $users : $groups);

		return $staff_sorted;
	}

	public function &_get_staff()
	{
		$staff_cache = array();
		// get all trackers, without using not yet set and/or user specific limited $this->trackers
		$_tracker = array_map(static function (array $cat) {
			return $cat['id'];
		}, array_filter($this->all_cats, static function(array $cat)
			{
				return is_array($cat['data']) && $cat['data']['type'] === 'tracker';
			}));
		array_unshift($_tracker, 0);
		foreach(['technicians', 'admins', 'users', 'usersANDtechnicians'] as $what)
		{
			$staff = array_fill_keys($_tracker, []);
			switch($what)
			{
				case 'users':
				case 'usersANDtechnicians':
					if(is_null($this->users) || $this->users === 'NULL')
					{
						$this->users = array();
					}
					foreach($_tracker as $t)
					{
						if(is_array($this->users[$t]))
						{
							$staff[$t] = array_merge($staff[$t], $this->users[$t]);
						}
					}
					if($what == 'users')
					{
						break;
					}
				case 'technicians':
					if(is_null($this->technicians) || $this->technicians === 'NULL')
					{
						$this->technicians = array();
					}
					foreach($_tracker as $t)
					{
						if(is_array($this->technicians[$t]))
						{
							$staff[$t] = array_merge($staff[$t], $this->technicians[$t]);
						}
					}
				// fall through, as technicians include admins
				case 'admins':
					if(is_null($this->admins) || $this->admins === 'NULL')
					{
						$this->admins = array();
					}
					foreach($_tracker as $t)
					{
						if(is_array($this->admins[$t]))
						{
							$staff[$t] = array_merge($staff[$t], $this->admins[$t]);
						}
					}
					break;
			}


			// split users and groups and resolve the groups into their users
			foreach($_tracker as $t)
			{
				$users = $groups = array();
				foreach(array_unique($staff[$t]) as $uid)
				{
					if($GLOBALS['egw']->accounts->get_type($uid) == 'g')
					{
						$groups[(string)$uid] = Api\Accounts::username($uid);
						foreach((array)$GLOBALS['egw']->accounts->members($uid, true) as $u)
						{
							if(!isset($users[(string)$u]))
							{
								$users[(string)$u] = Api\Accounts::username($u);
							}
						}
					}
					elseif(!isset($users[(string)$uid]) && is_numeric($uid))
					{
						$users[(string)$uid] = Api\Accounts::username($uid);
					}
				}

				// sort alphabetic
				natcasesort($users);
				natcasesort($groups);

				//_debug_array($staff);
				$staff_cache[$t]['users'][$what] = $users;
				$staff_cache[$t]['groups'][$what] = $groups;
			}
		}

		return $staff_cache;
	}

	/**
	 * Check if a user (default current user) is an admin for the given tracker
	 *
	 * @param int $tracker ID of tracker
	 * @param int $user = null ID of user, default current user $this->user
	 * @param boolean $checkGivenUser = false flag to force the check If the given User is admin, no matter if $this->user=0
	 * @return boolean
	 */
	function is_admin($tracker,$user=null,$checkGivenUser=false)
	{
		if (is_null($user)) $user = $this->user;

		$admins =& $this->get_staff($tracker,0,'admins');
		// evaluate $checkGivenUser flag to force the check If the given User is admin, no matter if $this->user=0
		// this is used and needed to control (email)notification on close-pending
		if ($checkGivenUser)
		{
			return isset($admins[$user]);
		}
		return $this->user===0 || isset($admins[$user]); // this->user is set to 0 by close_pending
	}

	/**
	 * Check if a user (default current user) is an technichan for the given tracker
	 *
	 * @param int $tracker ID of tracker
	 * @param int $user=null ID of user, default current user $this->user
	 * @return boolean
	 */
	function is_technician($tracker,$user=null,$checkgroups=false)
	{
		if (is_null($user)) $user = $this->user;

		$technicians =& $this->get_staff($tracker,$checkgroups ? 2 : 0,'technicians');

		return isset($technicians[$user]);
	}

	/**
	 * Check if a user (default current user) is an user for the given tracker
	 *
	 * If queue ACL access is NOT enabled, we return is_tracker_user() (user is non-anonymous and has tracker run-rights)
	 *
	 * @param int $tracker ID of tracker
	 * @param int $user = null ID of user, default current user $this->user
	 * @return boolean
	 */
	function is_user($tracker,$user=null)
	{
		if (is_null($user)) $user = $this->user;

		$users =& $this->get_staff($tracker,0,'users');

		return isset($users[$user]);
	}

	/**
	 * Check if a user (default current user) is staff member for the given tracker
	 *
	 * @param int $tracker ID of tracker
	 * @param int $user = null ID of user, default current user $this->user
	 * @return boolean
	 */
	function is_staff($tracker,$user=null)
	{
		if (is_null($user)) $user = $this->user;

		return ($this->is_technician($tracker,$user) || $this->is_admin($tracker,$user));
	}

	/**
	 * Check if a user (default current user) is anonymous
	 *
	 * @param int $user = null ID of user, default current user $this->user
	 * @return boolean
	 */
	function is_anonymous($user=null)
	{
		static $cache = array();	// some caching to not read Acl multiple times from the database ($user != $this->user)

		if (!$user) $user = $this->user;

		$anonymous =& $cache[$user];

		if (!isset($anonymous))
		{
			if ($user == $this->user)
			{
				$anonymous = $GLOBALS['egw']->acl->check('anonymous',1,'phpgwapi');
			}
			else
			{
				$rights = $GLOBALS['egw']->acl->get_all_location_rights($user,'phpgwapi', false);
				$anonymous = (boolean)$rights['anonymous'];
			}
		}
		return $anonymous;
	}

	/**
	 * Check if a user (default current user) is a non-anoymous user with run-rights for tracker
	 *
	 * @param int $user = null ID of user, default current user $this->user
	 * @return boolean
	 */
	function is_tracker_user($user=null)
	{
		static $cache = array();	// some caching to not read Acl multiple times from the database ($user != $this->user)

		if (is_null($user)) $user = $this->user;

		$is_user =& $cache[$user];

		if (!isset($is_user))
		{
			if ($this->is_anonymous($user))
			{
				$reason = 'anonymous';
				$is_user = false;
			}
			elseif ($user == $this->user)
			{
				$is_user = isset($GLOBALS['egw_info']['user']['apps']['tracker']);
				$reason = 'egw_info[user][apps][tracker] is '.(!$is_user ? 'NOT ' : '').'set';
			}
			else
			{
				$rights = $GLOBALS['egw']->acl->get_all_location_rights($user,'tracker', true);
				$is_user = (boolean)$rights['run'];
				$reason = 'has '.(!$is_user ? 'NO' : '').'run rights';
			}
		}
		//error_log(__METHOD__."($user) this->user=$this->user returning ($reason) ".array2string($is_user));
		return $is_user;
	}

	/**
	 * Check if given or current ticket is private and user is not creator, assignee or admin
	 *
	 * @param ?array $data = null array with ticket or null for $this->data
	 * @param int $user = null account_id or null for current user
	 * @return boolean true = deny access to private ticket, false grant access (ticket not private or access allowed)
	 */
	function deny_private(?array $data=null, $user=null)
	{
		if (!$user) $user = $this->user;
		if (!$data) $data = $this->data;
		$memberships = $GLOBALS['egw']->accounts->memberships($user, true);
		$memberships[] = $user;

		return $data['tr_private'] && !($user == $data['tr_creator'] || $this->is_admin($data['tr_tracker'],$user) ||
			$data['tr_assigned'] && array_intersect($memberships, $data['tr_assigned']));
	}

	/**
	 * Check if the queue of the given or current ticket hides it from the user
	 *
	 * The rules the ticket list applies, for a single ticket:
	 * - with queue ACL enabled, only the queue's users see its tickets (EGroupware admins see them all)
	 * - the queue's "creator" restriction: only the ticket's creator sees it
	 * - the queue's "group" restriction: only members of the ticket's group see it
	 * - with both restrictions, being either is enough
	 * Technicians and admins of the queue, and accounts the ticket is assigned to (directly or by
	 * group), are never restricted, nor is a user the ticket itself grants read access to, nor a
	 * system run (user 0). New tickets are not checked.
	 *
	 * @param ?array $data = null array with ticket or null for $this->data
	 * @param int $user = null account_id or null for current user
	 * @return boolean true = deny access, false = queue does not hide the ticket
	 */
	function deny_queue(?array $data=null, $user=null)
	{
		if (!$user) $user = $this->user;
		if (!$data) $data = $this->data;
		$tracker = $data['tr_tracker'] ?? null;
		if (!$user || empty($data['tr_id']) || !$tracker || $this->is_technician($tracker, $user))
		{
			return false;
		}
		$memberships = $GLOBALS['egw']->accounts->memberships($user, true);
		if (!empty($data['tr_assigned']) && array_intersect(array_merge($memberships, [$user]), (array)$data['tr_assigned']))
		{
			return false;
		}
		$is_current_user = $user == $GLOBALS['egw_info']['user']['account_id'];
		$deny = $this->enabled_queue_acl_access && !$this->is_user($tracker, $user) &&
			!($is_current_user && !empty($GLOBALS['egw_info']['user']['apps']['admin']));

		$restrictions = $this->restrictions[$tracker] ?? [];
		if (!$deny && (!empty($restrictions['creator']) || !empty($restrictions['group'])))
		{
			$deny = !(!empty($restrictions['creator']) && $data['tr_creator'] == $user ||
				!empty($restrictions['group']) && in_array($data['tr_group'], $memberships));
		}
		// read access from an entry-share link of this ticket opened in this session
		if ($deny && $is_current_user && (Api\Link\Sharing::session_rights('tracker', $data['tr_id']) & Acl::READ))
		{
			$deny = false;
		}
		return $deny;
	}

	/**
	 * Check what rights the current user has on a given or the current tracker item ($this->data) or a given tracker
	 *
	 * @param int $needed or'ed together: TRACKER_ADMIN|TRACKER_TECHNICIAN|TRACKER_ITEM_CREATOR|TRACKER_ITEM_ASSIGNEE
	 * @param int $check_only_tracker = null should only the given tracker be checked and NO $this->data specific checks be performed, default no
	 * @param int|array $data = null array with tracker item, integer tr_id or default null for loaded tracker item ($this->tracker)
	 * @param int $user = null for which user to check, default current user
	 * @param string $name = null something to put in error_log
	 * @return boolean true if user has the $needed rights, false otherwise
	 */
	function check_rights($needed,$check_only_tracker=null,$data=null,$user=null,$name=null)
	{
		if (!$user) $user = $this->user;

		if (!$data)
		{
			$data = $this->data;
		}
		elseif(!is_array($data))
		{
			$backup = $this->data;
			if (!($data = $this->read(array('tr_id' => $data))))
			{
				$access = false;
				$line = __LINE__;
			}
			$this->data = $backup;
		}
		$tracker = $check_only_tracker ? $check_only_tracker : $data['tr_tracker'];

		if (isset($access))
		{
			// nothing to do, already set
		}
		elseif (!$needed)
		{
			$access = false;
			$line = __LINE__;
		}
		// private tickets are only visible to creator, assignee and admins
		elseif(!$check_only_tracker && $this->deny_private($data,$user))
		{
			$access = false;
			$line = __LINE__.' (private)';
		}
		// tickets the queue hides from the user
		elseif(!$check_only_tracker && $this->deny_queue($data,$user))
		{
			$access = false;
			$line = __LINE__.' (queue)';
		}
		elseif ($needed & TRACKER_EVERYBODY)
		{
			$access = true;
			$line = __LINE__;
		}
		// item creator
		elseif (!$check_only_tracker && $needed & TRACKER_ITEM_CREATOR && $user == $data['tr_creator'])
		{
			$access = true;
			$line = __LINE__;
		}
		// item group
		elseif (!$check_only_tracker && $needed & TRACKER_ITEM_GROUP &&
			($memberships = $GLOBALS['egw']->accounts->memberships($user,true)) && in_array($data['tr_group'],$memberships))
		{
			$access = true;
			$line = __LINE__;
		}
		// tracker user
		elseif ($needed & TRACKER_USER && $this->is_tracker_user($user))
		{
			$access = true;
			$line = __LINE__;
		}
		// tracker admins and technicians
		elseif ($tracker)
		{
			if ($needed & TRACKER_ADMIN && $this->is_admin($tracker,$user))
			{
				$access = true;
				$line = __LINE__;
			}
			elseif ($needed & TRACKER_TECHNICIAN && $this->is_technician($tracker,$user))
			{
				$access = true;
				$line = __LINE__;
			}
		}
		if (isset($access))
		{
			// nothing to do, already set
		}
		// new items: everyone is the owner of new items
		elseif (!$check_only_tracker && !$data['tr_id'])
		{
			$access = !!($needed & (TRACKER_ITEM_CREATOR|TRACKER_ITEM_NEW));
			$line = __LINE__;
		}
		// assignee
		elseif (!$check_only_tracker && ($needed & TRACKER_ITEM_ASSIGNEE) && $data['tr_assigned'])
		{
			foreach((array)$data['tr_assigned'] as $assignee)
			{
				if ($user == $assignee)
				{
					$access = true;
					$line = __LINE__;
					break;
				}
				// group assinged
				if ($this->allow_assign_groups && $assignee < 0)
				{
					if (($members = $GLOBALS['egw']->accounts->members($assignee,true)) && in_array($user,$members))
					{
						$access = true;
						$line = __LINE__;
						break;
					}
				}
			}
		}
		if (!isset($access))
		{
			$access = false;
			$line = __LINE__;
		}
		//error_log(__METHOD__."($needed, $check_only_tracker, tr_id=$data[tr_id], user=$user) '$name' returning in $line ".array2string($access).(!$needed ? ': '.function_backtrace() : ''));
		unset($name);
		return $access;
	}

	/**
	 * Check access to the file store
	 *
	 * We need to map Tracker ACL to read or write access of the filestore:
	 * - read access: a non-anonymous Tracker user, plus beeing able to read the tracker item
	 * - write access: user is allowed to upload files or link with other entries
	 *
	 * @param int|array $id id of entry or entry array
	 * @param int $check Acl::READ for read and Acl::EDIT for write or delete access
	 * @param string $rel_path = null currently not used in Tracker
	 * @param int $user = null for which user to check, default current user
	 * @return boolean true if access is granted or false otherwise
	 */
	function file_access($id,$check,$rel_path=null,$user=null)
	{
		unset($rel_path);	// unused, but required by function signature
		static $cache = array();	// as tracker does NOT cache read items, we run a cache here to not query items multiple times

		if (!$user) $user = $this->user;

		// not cached for tickets with a share link in the session: their files may be shared or not, see Api\Link\Sharing::files_check()
		if (!is_array($id) && !Api\Link\Sharing::session_has_link('tracker', $id))
		{
			$access =& $cache[$user][(int)$id][$check];
		}
		if (!isset($access))
		{
			$needed = $check == Acl::READ ? TRACKER_USER : $this->field_acl['link_to'];
			$name = 'file_access '.($check == Acl::READ ? 'read' : 'write');

			$access = $this->check_rights($needed,null,$id,$user,$name);
		}
		//error_log(__METHOD__."($id,$check,'$rel_path',$user) returning ".array2string($access));
		return $access;
	}

	/**
	 * Read what file_access() needs for several tickets at once
	 *
	 * Registered as 'file_access_rows', so Api\Link::file_access_multiple() can answer a whole
	 * directory listing's worth of access checks without reading one ticket per query. It returns
	 * rows only - every verdict still comes from file_access()/check_rights() above, which takes
	 * such a row in place of a tr_id.
	 *
	 * These are the full ticket rows plus the assignees, which is what the access check reads:
	 * check_rights() looks at tr_creator, tr_group and tr_tracker, deny_private() additionally
	 * at tr_private and tr_assigned, and deny_queue() at tr_id, tr_tracker, tr_creator, tr_group
	 * and tr_assigned. What read() fetches beyond that - the bounties, the replies and the
	 * see_restricted_replies flag they decide - costs a query per ticket each and is never
	 * consulted by any of them, so it is left out. Do not use these rows for anything but that check.
	 *
	 * @param int[] $ids
	 * @return array tr_id => ticket pairs, tickets that do not exist are left out
	 */
	function file_access_rows(array $ids)
	{
		if (!($rows = parent::readRows($ids)))
		{
			return $rows;
		}
		foreach($rows as &$row)
		{
			$row['tr_assigned'] = array();
		}
		unset($row);

		foreach($this->db->select(self::ASSIGNEE_TABLE, 'tr_id,tr_assigned',
			array('tr_id' => array_keys($rows)), __LINE__, __FILE__, false, '', 'tracker') as $assignee)
		{
			if (isset($rows[$assignee['tr_id']]))
			{
				$rows[$assignee['tr_id']]['tr_assigned'][] = $assignee['tr_assigned'];
			}
		}
		return $rows;
	}

	/**
	 * Check if users is allowed to vote - has not already voted
	 *
	 * @param int $tr_id tracker-id
	 * @param ?int $user account_id
	 * @param string $ip =null IP, if it should be checked too
	 * @return int|boolean true for no rights, timestamp voted or null
	 */
	function check_vote($tr_id, $user=null, $ip=null)
	{
		if (is_null($tr_id)) $tr_id = $this->data['tr_id'];

		if (!$tr_id || !$this->check_rights($this->field_acl['vote'],null,null,null,'vote')) return true;

		if (!isset($ip) || $this->is_anonymous())
		{
			$ip = $_SERVER['REMOTE_ADDR'].(isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? ':'.$_SERVER['HTTP_X_FORWARDED_FOR'] : '');
		}
		if (($time = parent::check_vote($tr_id, $user ?: $this->user, $ip)))
		{
			$time += $this->tz_offset_s;
		}
		return $time;
	}

	/**
	 * Cast vote for given tracker-item
	 *
	 * @param int $tr_id = null tracker-id, default current tracker-item ($this->data)
	 * @param int $user account_id
	 * @param string $ip IP
	 * @return boolean true = vote casted, false=already voted before
	 */
	function cast_vote($tr_id=null, $user=null, $ip=null)
	{
		if (is_null($tr_id)) $tr_id = $this->data['tr_id'];

		if ($this->check_vote($tr_id, $user ?? $this->user)) return false;

		return parent::cast_vote($tr_id, $user ?? $this->user,
			$ip ?? $_SERVER['REMOTE_ADDR'].(isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? ':'.$_SERVER['HTTP_X_FORWARDED_FOR'] : ''));
	}

	/**
	 * Get tracker specific labels: tracker, version, categorie
	 *
	 * The labels are saved as categories and can be tracker specific (sub-cat of the tracker) or for all trackers.
	 * The "cat_data" column stores if a tracker-cat is a "tracker", "version", "cat" or empty.
	 * Labels need to be either tracker specific or global and NOT in denyglobal.
	 *
	 * @param string $type = 'tracker' 'tracker', 'version', 'cat', 'resolution'
	 * @param int $tracker = null tracker to use or null to use $this->data['tr_tracker']
	 * @param int &$default = null on return default, if it is set
	 */
	function get_tracker_labels($type='tracker', $tracker=null, &$default=null)
	{
		if (is_null($this->all_cats))
		{
			if (!isset($GLOBALS['egw']->categories))
			{
				$GLOBALS['egw']->categories = new Api\Categories($this->user,'tracker');
			}
			if (isset($GLOBALS['egw']->categories) && $GLOBALS['egw']->categories->app_name == 'tracker')
			{
				$cats = $GLOBALS['egw']->categories;
			}
			else
			{
				$cats = new Api\Categories($this->user,'tracker');
			}
			$this->all_cats = $cats->return_array('all',0,false);
			if (!is_array($this->all_cats)) $this->all_cats = array();
			//_debug_array($this->all_cats);
		}
		if (!$tracker) $tracker = $this->data['tr_tracker'] ?? null;

		$labels = array();
		$default = $none_id = null;
		foreach($this->all_cats as $cat)
		{
			$cat_data =& $cat['data'];
			$cat_type = isset($cat_data['type']) ? $cat_data['type'] : 'cat';
			if ($cat_type == $type &&	// cats need to be either tracker specific or global and tracker NOT in denyglobal
				(!$cat['parent'] && !($tracker && isset($cat_data['denyglobal']) && is_array($cat_data['denyglobal']) && in_array($tracker, $cat_data['denyglobal'])) ||
				$cat['main'] == $tracker && $cat['id'] != $tracker))
			{
				$labels[$cat['id']] = $cat['name'];
				// set default with precedence to tracker specific one
				if (is_array($cat_data) && isset($cat_data['isdefault']) && $cat_data['isdefault'] && (!isset($default) || $cat['main'] == $tracker))
				{
					$default = $cat['id'];
				}
				if ($cat['name'] == 'None' && (!isset($none_id) || $cat['main'] == $tracker))
				{
					$none_id = $cat['id'];
				}
			}
		}
		// if no default specified, fall back to id of cat with name "None"
		if (!isset($default) && isset($none_id))
		{
			$default = $none_id;
		}

		if ($type === 'tracker' && empty($GLOBALS['egw_info']['user']['apps']['admin']) && $this->enabled_queue_acl_access)
		{
			foreach (array_keys($labels) as $tracker_id)
			{
				if (!$this->is_user($tracker_id,$this->user) && !$this->is_technician($tracker_id,$this->user) && !$this->is_admin($tracker_id,$this->user))
				{
					unset($labels[$tracker_id]);
				}
			}
		}

		$user_cat_default = $GLOBALS['egw_info']['user']['preferences']['tracker'][$tracker.'_cat_default'] ?? null;
		if ($type == 'cat' && $user_cat_default && $labels[$user_cat_default])
		{
			$default = $user_cat_default;
		}

		natcasesort($labels);

		//echo "botracker::get_tracker_labels('$type',$tracker)"; _debug_array($labels);
		return $labels;
	}

	/**
	 * Get tracker specific stati
	 *
	 * There's a bunch of pre-defined stati, plus statis stored as labels, which can be per tracker
	 *
	 * @param int $tracker = null tracker to use of null to use $this->data['tr_tracker']
	 * @param boolean $closed True to get 'closed' stati, false to get open stati, null for all
	 */
	function get_tracker_stati($tracker=null, $closed = null)
	{
		$stati = self::$stati + $this->get_tracker_labels('stati',$tracker);
		if($closed === null) return $stati;

		$filtered = (!$closed ? array(self::STATUS_OPEN    => 'Open(status)') : array(self::STATUS_CLOSED  => 'Closed'));

		foreach($stati as $id => $name)
		{
			if($id > 0 && $data = $GLOBALS['egw']->categories->id2name($id,'data'))
			{
				if ($closed == ($data['closed'] ?? null)) $filtered[$id] = $name;
			}
		}
		return $filtered;
	}

	/**
	 * Check if the given status is a closed status
	 *
	 * @param int $status ID of a status
	 * @param int [$tracker] Optional tracker queue ID.  If not provided, current tracker
	 *	will be used
	 */
	public function is_closed_status($status, $tracker = null)
	{
		$stati = $this->get_tracker_stati($tracker, true);
		return (array_key_exists($status, $stati));
	}
	/**
	 * Get tracker and category specific priorities
	 *
	 * Currently priorities are a fixed list with numeric values from 1 to 9 as keys and customizable labels
	 *
	 * @param int|int[] $tracker = null tracker(s) to use or null to use tracker unspecific priorities
	 * @param int $cat_id = null category to use or null to use category unspecific priorities
	 * @param boolean $remove_empty = true should empty labels be displayed, default no
	 * @param int& $default =null on return default, if it is set
	 * @return array
	 */
	function get_tracker_priorities($tracker=null,$cat_id=null,$remove_empty=true, &$default = null)
	{
		if (is_array($tracker))
		{
			$tracker = count($tracker) > 1 ? 0 : array_shift($tracker);
		}
		if (!$tracker || !is_scalar($tracker))
		{
			$tracker = 0;
		}
		if (isset($this->priorities[$tracker.'-'.$cat_id]))
		{
			$prios = $this->priorities[$tracker.'-'.$cat_id];
		}
		elseif (isset($this->priorities[$tracker]))
		{
			$prios = $this->priorities[$tracker];
		}
		elseif (isset($this->priorities['0-'.$cat_id]))
		{
			$prios = $this->priorities['0-'.$cat_id];
		}
		elseif(isset($this->priorities[0]))
		{
			$prios = $this->priorities[0];
		}
		else
		{
			$prios = self::$stock_priorities;
		}
		$default = $prios['default'] ?? 5;
		unset($prios['default']);

		if ($remove_empty)
		{
			foreach($prios as $key => $val)
			{
				if ($val === '') unset($prios[$key]);
			}
		}
		//echo "<p>".__METHOD__."(tracker=$tracker,$remove_empty) prios=".array2string($prios)."</p>\n";
		return $prios;
	}

	/**
	 * Set the default category for the given tracker
	 *
	 * @param int $tracker
	 * @param int $category
	 * @param string $type
	 */
	public function set_default_category($tracker = null, $category = false, $type = 'cat')
	{
		foreach($this->all_cats as $cat)
		{
			$cat_data =& $cat['data'];
			if (isset($cat_data) && !is_array($cat_data))
			{
				$cat_data = $cat_data ? json_php_unserialize($cat_data) : [];
			}
			$cat_type = isset($cat_data['type']) ? $cat_data['type'] : 'cat';
			if ($cat_type == $type &&	// cats need to be tracker specific
				($cat['main'] == $tracker && $cat['id'] != $tracker ||
				!$tracker && !$cat['parent'] // or global
			))
			{
				if($cat['id'] == $category)
				{
					$cat_data['isdefault'] = true;
				}
				else
				{
					unset($cat_data['isdefault']);
				}
				$GLOBALS['egw']->categories->edit($cat);
			}
		}
		// Need to reset before they're available
		$this->all_cats = null;
		$this->load_config();
		$this->init();
	}

	/**
	 * Check if the given tracker uses category specific priorities and eg. need to reload of user changes the cat
	 *
	 * @param int $tracker
	 * @return boolean
	 */
	function tracker_has_cat_specific_priorities($tracker)
	{
		if (!$this->priorities) return false;

		$prefix = (int)$tracker.'-';
		$len = strlen($prefix);
		foreach(array_keys($this->priorities) as $key)
		{
			if (substr($key,0,$len) == $prefix || substr($key,0,2) == '0-') return true;
		}
		return false;
	}

	/**
	 * Reload the labels (tracker, cats, versions, projects)
	 *
	 */
	function reload_labels()
	{
		unset($this->all_cats);
		$this->trackers = $this->get_tracker_labels();
	}

	/**
	 * Get the canned response via it's id
	 *
	 * Canned responses are now saved in the the data array, as the description is limited to 255 chars, which is to small.
	 *
	 * @param int $id
	 * @return string|boolean string with the response or false if id not found
	 */
	function get_canned_response($id)
	{
		foreach($this->all_cats as $cat)
		{
			if(is_array($cat['data']) && $cat['data']['type'] == 'response' && $cat['id'] == $id)
			{
				return $cat['data']['response'] ? $cat['data']['response'] : $cat['description'];
			}
		}
		return false;
	}

	/**
	 * Try to autoassign to a new tracker item
	 *
	 * @return int|boolean account_id or false
	 */
	function autoassign()
	{
		foreach($this->all_cats as $cat)
		{
			if ($cat['id'] == $this->data['cat_id'])
			{
				$user = $cat['data']['autoassign'];

				if ($user && $this->is_technician($this->data['tr_tracker'],$user,true))
				{
					return $this->data['tr_assigned'] = $user;
				}
			}
		}
		return false;
	}

	/**
	 * get title for an tracker item identified by $entry
	 *
	 * Is called as hook to participate in the linking
	 *
	 * @param int|array $entry int ts_id or array with tracker item
	 * @return string|boolean string with title, null if tracker item not found, false if no perms to view it
	 */
	function link_title( $entry )
	{
		if (!is_array($entry))
		{
			$entry = $this->read( $entry );
		}
		if (!$entry)
		{
			return $entry;
		}
		return $this->trackers[$entry['tr_tracker']].' #'.$entry['tr_id'].': '.$entry['tr_summary'];
	}

	/**
	 * get titles for multiple tracker items
	 *
	 * Is called as hook to participate in the linking
	 *
	 * @param array $ids array with tracker id's
	 * @return array with titles, see link_title
	 */
	function link_titles( $ids )
	{
		$titles = array();
		if (($tickets = $this->search(array('tr_id' => $ids),'tr_id,tr_tracker,tr_summary,tr_private,tr_creator,tr_group')))
		{
			// search() by id alone does not apply the private / queue restrictions: check them like read() does
			$assigned = [];
			foreach($this->db->select(self::ASSIGNEE_TABLE, 'tr_id,tr_assigned', ['tr_id' => array_column($tickets, 'tr_id')],
				__LINE__, __FILE__, false, '', 'tracker') as $row)
			{
				$assigned[$row['tr_id']][] = $row['tr_assigned'];
			}
			foreach($tickets as $ticket)
			{
				$ticket['tr_assigned'] = $assigned[$ticket['tr_id']] ?? [];
				// false = no permission, as link_title() returns via read()
				$titles[$ticket['tr_id']] = $this->deny_private($ticket) || $this->deny_queue($ticket) ? false :
					$this->link_title($ticket);
			}
		}
		// we assume all not returned tickets are not readable by the user, as we notify Link about each deleted ticket
		foreach($ids as $id)
		{
			if (!isset($titles[$id])) $titles[$id] = false;
		}
		return $titles;
	}

	/**
	 * query tracker for entries matching $pattern, we search only open entries
	 *
	 * Is called as hook to participate in the linking
	 *
	 * @param string $pattern pattern to search
	 * @param array $options Array of options for the search
	 * @return array with ts_id - title pairs of the matching entries
	 */
	function link_query( $pattern, Array &$options = array() )
	{
		$limit = false;
		$result = array();
		if($options['start'] || $options['num_rows']) {
			$limit = array($options['start'], $options['num_rows']);
		}
		$filter[]=Api\Db\SqlFragment::raw('tr_status != '. self::STATUS_DELETED);
		$filter['tr_tracker']=array_keys($this->trackers);
		foreach((array) $this->search($pattern,false,'tr_modified DESC','','%',false,'OR',$limit,$filter) as $item )
		{
			if ($item) $result[$item['tr_id']] = $this->link_title($item);
		}
		$options['total'] = $this->total;
		return $result;
	}

	/**
	 * query rows for the nextmatch widget
	 *
	 * @param array $query with keys 'start', 'search', 'order', 'sort', 'col_filter'
	 *	For other keys like 'filter', 'cat_id' you have to reimplement this method in a derived class.
	 * @param array &$rows returned rows/competitions
	 * @param array &$readonlys eg. to disable buttons based on Acl, not use here, maybe in a derived class
	 * @param string $join = '' sql to do a join, added as is after the table-name, eg. ", table2 WHERE x=y" or
	 *	"LEFT JOIN table2 ON (x=y)", Note: there's no quoting done on $join!
	 * @param boolean $need_full_no_count = false If true an unlimited query is run to determine the total number of rows, default false
	 * @return int total number of rows
	 */
	function get_rrows(&$query, &$rows, &$readonlys, $join=true, $need_full_no_count=false, $only_keys=false, $extra_cols=array())
	{
		if($query['filter'])
		{
			$query['col_filter'][] = Api\Db\SqlFragment::raw(
				$this->date_filter($query['filter'],$query['startdate'],$query['enddate'],$query['order'])
			);
		}
		return parent::get_rows($query,$rows,$readonlys,$join,$need_full_no_count,$only_keys,$extra_cols);
	}

	/**
	 * Alias for get_rrows(), for generic callers (eg. Api\Storage\RowsIterator) that only know
	 * about a get_rows() method and would otherwise silently fall back to the inherited generic
	 * Api\Storage\Base::get_rows(), missing tracker's own query building (date/version/linked
	 * filters, default trackers, ...) that get_rrows() (and tracker_ui's override of it) does.
	 *
	 * Note: $query is intentionally not taken by reference here (unlike get_rrows()), to keep
	 * this method's signature compatible with the inherited Api\Storage\Base::get_rows() it aliases.
	 *
	 * @param array $query with keys 'start', 'search', 'order', 'sort', 'col_filter'
	 * @param array &$rows returned rows/competitions
	 * @param array &$readonlys eg. to disable buttons based on Acl
	 * @param string $join = true see get_rrows()
	 * @param boolean $need_full_no_count = false see get_rrows()
	 * @return int total number of rows
	 */
	function get_rows($query, &$rows, &$readonlys, $join=true, $need_full_no_count=false, $only_keys=false, $extra_cols=array())
	{
		return $this->get_rrows($query,$rows,$readonlys,$join,$need_full_no_count,$only_keys,$extra_cols);
	}

	/**
	 * Add a new tracker-queue
	 *
	 * @param string $name
	 * @param string $color
	 * @return int|boolean integer tracker-id on success or false otherwise
	 */
	function add_tracker($name, $color = '')
	{
		$cats = new Api\Categories(Api\Categories::GLOBAL_ACCOUNT,'tracker');	// global cat!
		if ($name && ($id = $cats->add(array(
			'name'   => $name,
			'descr'  => 'tracker',
			'data'   => serialize(array('type' => 'tracker', 'color' => $color)),
			'access' => 'public',
		))))
		{
			$this->trackers[$id] = $name;


			return $id;
		}
		return false;
	}

	/**
	 * Change color for a tracker-queue
	 *
	 * @param int $tracker
	 * @param string $color
	 * @return boolean
	 */
	function change_color_tracker($tracker, $color)
	{
		$cats = new Api\Categories(Api\Categories::GLOBAL_ACCOUNT,'tracker');
		if ($tracker > 0 && ($data = $cats->read($tracker)))
		{
			$data['data']['color'] = $color;
			$cats->edit($data);
			return true;
		}
		return false;
	}

	/**
	 * Rename a tracker-queue
	 *
	 * @param int $tracker
	 * @param string $name
	 * @return boolean true on success or false otherwise
	 */
	function rename_tracker($tracker,$name)
	{
		$cats = new Api\Categories(Api\Categories::GLOBAL_ACCOUNT,'tracker');
		if ($tracker > 0 && !empty($name) && ($data = $cats->read($tracker)))
		{
			if ($data['name'] != $name)
			{
				$data['name'] = $this->trackers[$tracker] = $name;
				$cats->edit($data);
			}
			return true;
		}
		return false;
	}

	/**
	 * Delete a tracker include all items, categories, staff, ...
	 *
	 * @param int $tracker
	 * @return boolean true on success, false otherwise
	 */
	function delete_tracker($tracker)
	{
		if (!$tracker) return false;

		if (!is_object($this->historylog))
		{
			$this->historylog = new Api\Storage\History('tracker');
		}
		$ids = $this->query_list($this->table_name.'.tr_id','',array('tr_tracker' => $tracker));
		if ($ids) $this->historylog->delete($ids);

		$GLOBALS['egw']->categories->delete($tracker, true);

		// Remove from customfields
		$cfs = Api\Storage\Customfields::get('tracker');
		foreach($cfs as &$cf)
		{
			if(is_array($cf['type2']) && in_array($tracker, $cf['type2']))
			{
				array_splice($cf['type2'], array_search($tracker, $cf['type2']), 1);
			}
		}
		Api\Storage\Customfields::save('tracker', $cfs);

		$this->reload_labels();
		unset($this->admins[$tracker]);
		unset($this->technicians[$tracker]);
		unset($this->users[$tracker]);
		$this->mailhandling[$tracker]['interval'] = 0; // Cancel async job
		$this->delete(array('tr_tracker' => $tracker));
		$this->save_config();

		return true;
	}

	/**
	 * Save the tracker configuration stored in various class-vars
	 */
	function save_config()
	{
		foreach($this->config_names as $name)
		{
			#echo "<p>calling Api\Config::save_value('$name','{$this->$name}','tracker')</p>\n";
			Api\Config::save_value($name,$this->$name,'tracker');
		}
		self::set_async_job($this->pending_close_days > 0);

		$mailhandler = new tracker_mailhandler();
		foreach((array)$this->mailhandling as $queue_id => $handling) {
			$mailhandler->set_async_job($queue_id, $handling['interval']);
		}
	}

	/**
	 * Load the tracker config into various class-vars
	 *
	 */
	function load_config()
	{
		$migrate_config = false;	// update old config-values, can be removed soon
		foreach((array)Api\Config::read('tracker') as $name => $value)
		{
			if (substr($name,0,13) == 'notification_')	// update old config-values, can be removed soon
			{
				$this->notification[0][substr($name,13)] = $value;
				Api\Config::save_value($name,null,'tracker');
				$migrate_config = true;
				continue;
			}
			$this->$name = $value;
		}
		if ($migrate_config)	// update old config-values, can be removed soon
		{
			foreach($this->notification as $name => $value)
			{
				Api\Config::save_value($name,$value,'tracker');
			}
		}

		if (is_array($this->notification) && !$this->notification[0]['lang'])
		{
			$this->notification[0]['lang'] = $GLOBALS['egw']->preferences->default_prefs('common', 'lang');
		}
		foreach(array(
			'tr_summary'     => TRACKER_ITEM_CREATOR|TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'tr_tracker'     => TRACKER_ITEM_NEW|TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'cat_id'         => TRACKER_ITEM_CREATOR|TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'tr_version'     => TRACKER_ITEM_CREATOR|TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'tr_status'      => TRACKER_ITEM_CREATOR|TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'tr_description' => TRACKER_ITEM_NEW,
			'tr_creator'     => TRACKER_ADMIN,
			'tr_assigned'    => TRACKER_ITEM_CREATOR|TRACKER_ADMIN,
			'tr_private'     => TRACKER_ITEM_CREATOR|TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'tr_budget'      => TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'tr_resolution'  => TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'tr_completion'  => TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'tr_priority'    => TRACKER_ITEM_CREATOR|TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'tr_startdate'   => TRACKER_ITEM_CREATOR|TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'tr_duedate'     => TRACKER_ITEM_CREATOR|TRACKER_ADMIN,
			'tr_cc'			 => TRACKER_ITEM_CREATOR|TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'tr_group'		 => TRACKER_TECHNICIAN|TRACKER_ADMIN,
			'customfields'   => TRACKER_ITEM_CREATOR|TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			// set automatic by botracker::save()
			'tr_id'          => 0,
			'tr_created'     => 0,
			'tr_modifier'    => 0,
			'tr_modified'    => 0,
			'tr_closed'      => 0,
			// pseudo fields used in edit
			'link_to'        => TRACKER_ITEM_CREATOR|TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'canned_response' => TRACKER_ITEM_ASSIGNEE|TRACKER_ADMIN,
			'reply_message'  => TRACKER_USER,
			'edit_own_reply' => 0,
			'edit_reply'     => TRACKER_ADMIN|TRACKER_TECHNICIAN,
			'add'            => TRACKER_USER,
			'vote'           => TRACKER_EVERYBODY,	// TRACKER_USER for NO anon user
			'bounty'         => TRACKER_EVERYBODY,
			'no_notifications'	=> TRACKER_ITEM_ASSIGNEE|TRACKER_TECHNICIAN|TRACKER_ADMIN,
		) as $name => $value)
		{
			if (!isset($this->field_acl[$name])) $this->field_acl[$name] = $value;
		}

		// Add date filters if using start/due dates
		if($this->show_dates)
		{
			$this->date_filters = array(
				'started'  => false,
				'upcoming' => false
			) + $this->date_filters;
		}
	}

	/**
	 * Check if exist and if not start or stop an async job to close pending items
	 *
	 * @param boolean $start = true true=start, false=stop
	 */
	static function set_async_job($start=true)
	{
		//echo '<p>'.__METHOD__.'('.($start?'true':'false').")</p>\n";

		$async = new Api\Asyncservice();

		if ($start === !$async->read('tracker-close-pending'))
		{
			if ($start)
			{
				$async->set_timer(array('hour' => '*'),'tracker-close-pending','tracker.tracker_bo.close_pending',null);
			}
			else
			{
				$async->cancel_timer('tracker-close-pending');
			}
		}
	}

	/**
	 * Close pending tracker items, which are not answered withing $this->pending_close_days days
	 */
	function close_pending()
	{
		$this->user = 0;	// we dont want to run under the id of the current or the user created the async job

		if (($ids = $this->query_list('tr_id','tr_id',array(
			'tr_status' => self::STATUS_PENDING,
			Api\Db\SqlFragment::raw('tr_modified < '.(int)(time()-$this->pending_close_days*24*60*60)),
		))))
		{
			if (($default_lang = $GLOBALS['egw']->preferences->default_prefs('common','lang')) &&	// load the system default language
				Api\Translation::$userlang != $default_lang)
			{
				$save_lang = $GLOBALS['egw_info']['user']['preferences']['common']['lang'];
				$GLOBALS['egw_info']['user']['preferences']['common']['lang'] = $default_lang;
				Api\Translation::init();
			}
			Api\Translation::add_app('tracker');

			foreach($ids as $tr_id)
			{
				if ($this->read($tr_id))
				{
					$this->data['tr_status'] = self::STATUS_CLOSED;
					$this->data['reply_message'] = lang('This Tracker item was closed automatically by the system. It was previously set to a Pending status, and the original submitter did not respond within %1 days.',$this->pending_close_days);
					$this->save();
				}
			}
			if ($save_lang)
			{
				$GLOBALS['egw_info']['user']['preferences']['common']['lang'] = $save_lang;
				Api\Translation::init();
			}
		}
	}

	/**
	 * Read bounties specified by the given keys
	 *
	 * Reimplement to convert to user-time
	 *
	 * @param array|int $keys array with key(s) or integer bounty-id
	 * @return array with bounties
	 */
	function read_bounties($keys)
	{
		if (!$this->allow_bounties) return array();

		if (($bounties = parent::read_bounties($keys)))
		{
			foreach($bounties as $n => $bounty)
			{
				foreach(array('bounty_created','bounty_confirmed') as $name)
				{
					if ($bounty[$name]) $bounties[$n][$name] += $this->tz_offset_s;
				}
			}
		}
		return $bounties;
	}

	/**
	 * Save or update a bounty
	 *
	 * @param array &$data
	 * @return int|boolean integer bounty_id or false on error
	 */
	function save_bounty(array &$data)
	{
		if (!$this->allow_bounties) return false;

		if (($new = !$data['bounty_id']))	// new bounty
		{
			if (!$data['bounty_amount'] || !$data['bounty_name'] || !$data['bounty_email']) return false;

			$data['bounty_creator'] = $this->user;
			$data['bounty_created'] = $this->now;
			if (!$data['tr_id']) $data['tr_id'] = $this->data['tr_id'];
		}
		else
		{
			if (!$this->is_admin($this->data['tr_tracker']) ||
				!($bounties = $this->read_bounties(array('bounty_id' => $data['bounty_id']))))
			{
				return false;
			}
			$old = $bounties[0];

			$data['bounty_confirmer'] = $this->user;
			$data['bounty_confirmed'] = $this->now;
		}
		// convert to server-time
		foreach(array('bounty_created','bounty_confirmed') as $name)
		{
			if ($data[$name]) $data[$name] -= $this->tz_offset_s;
		}
		if (($data['bounty_id'] = parent::save_bounty($data)))
		{
			$this->_bounty2history($data,$old);
		}
		// convert back to user-time
		foreach(array('bounty_created','bounty_confirmed') as $name)
		{
			if ($data[$name]) $data[$name] += $this->tz_offset_s;
		}
		return $data['bounty_id'];
	}

	/**
	 * Delete a bounty, the bounty must not be confirmed and you must be an tracker-admin!
	 *
	 * @param int $id
	 * @return boolean true on success or false otherwise
	 */
	function delete_bounty($id)
	{
		//echo "<p>botracker::delete_bounty($id)</p>\n";
		if (!($bounties = $this->read_bounties(array('bounty_id' => $id))) ||
			$bounties[0]['bounty_confirmed'] || !$this->is_admin($this->data['tr_tracker']))
		{
			return false;
		}
		if (parent::delete_bounty($id))
		{
			$this->_bounty2history(null,$bounties[0]);

			return true;
		}
		return false;
	}

	/**
	 * Historylog a bounty
	 *
	 * @internal
	 * @param array $new new value
	 * @param array $old = null old value
	 */
	function _bounty2history($new,$old=null)
	{
		if (!is_object($this->historylog))
		{
			$this->historylog = new Api\Storage\History('tracker');
		}
		if (is_null($new) && $old)
		{
			$status = 'xb';	// bounty deleted
		}
		elseif ($new['bounty_confirmed'])
		{
			$status = 'Bo';	// bounty confirmed
		}
		else
		{
			$status = 'bo';	// bounty set
		}
		$this->historylog->add($status,$this->data['tr_id'],$this->_serialize_bounty($new),$this->_serialize_bounty($old));
	}

	/**
	 * Serialize the bounty for the historylog
	 *
	 * @internal
	 * @param array $bounty
	 * @return string
	 */
	function _serialize_bounty($bounty)
	{
		return !is_array($bounty) ? $bounty : '#'.$bounty['bounty_id'].', '.$bounty['bounty_name'].' <'.$bounty['bounty_email'].
			'> ('.$GLOBALS['egw']->accounts->id2name($bounty['bounty_creator']).') '.
			$bounty['bounty_amount'].' '.$this->currency.($bounty['bounty_confirmed'] ? ' Ok' : '');
	}

	/**
	 * Provide response data of get_ticketId to client-side
	 * JSON response to client with data = (int)ticket_id
	 * or 0 if there was no ticket registered for the given subject
	 *
	 * @param string $_subject
	 */
	function ajax_getTicketId($_subject='')
	{
		$response  = Api\Json\Response::get();
		$response->data($this->get_ticketId($_subject));
	}

	/**
	 * Try to extract a ticket number from a subject line
	 *
	 * @param string the subjectline from the incoming message, may be modified when we find some id, but not matching available trackers
	 * @return int ticket ID, or 0 of no ticket ID was recognized
	 */
	function get_ticketId(&$subj='')
	{
		if (empty($subj))
		{
			return 0; // Don't bother...
		}

		// The subject line is expected to be in the format:
		// [Re: |Fwd: |etc ]<Tracker name> #<id>: <Summary>
		// allow colon or dash to separate Id from summary, as our notifications use a dash (' - ') and not a colon (': ')
		$tr_data = null;
		if(!preg_match_all("/(.*)( ?#[0-9]+:? ?-? )(.*)$/", $subj, $tr_data) && !$tr_data[2])
		{
			return 0; //
		}
		if(strpos($tr_data[1][0], '#') !== false) // there is more than one part of the subject, that could be a tracker ID
		{
			// try once more, and modify the tr_data as we go for comparsion with tracker subject
			$buff = $tr_data;
			unset($tr_data);
			preg_match_all("/(.*)( #[0-9]+:? ?-? )(.*)$/", $buff[1][0], $tr_data);
			$tr_data[0][0] = $buff[0][0];
			$tr_data[3][0] = $tr_data[3][0] . $buff[2][0] . $buff[3][0];
		}
		$tr_id = null;
		$tracker_id = preg_match_all("/[0-9]+/", $tr_data[2][0], $tr_id) ? $tr_id[0][0] : null;
		if(!is_numeric($tracker_id))
		{
			return 0;
		} // nothing found that looks like an ID
		//error_log(__METHOD__.array2string(array(0=>$tracker_id,1=>$subj)));
		// reply matching keeps the previous private-ticket rule of search()
		$per_queue = $this->private_acl_per_queue;
		$this->private_acl_per_queue = false;
		try {
			$trackerData = $this->search(array('tr_id' => $tracker_id), ['tr_id', 'tr_summary']);
		}
		finally {
			$this->private_acl_per_queue = $per_queue;
		}
		if(is_numeric($tracker_id) && empty($trackerData)) // we have a numeric ID, but we could not find it in our database, is it external?
		{
			// we modify the subject as external tracker ids mess up our recognition of tracker ids
			if($tracker_id > 0)
			{
				$subj = $tr_data[1][0] . str_replace('#', 'ID:', $tr_data[2][0]) . $tr_data[3][0];
			}
			return 0;
		}

		// One exact match
		if(count($trackerData) == 1 && $trackerData[0]['tr_summary'] == $tr_data[3][0])
		{
			return $tracker_id;
		}

		// Looser match on subject that allows a few characters difference
		$best_match = false;
		$best_similarity = 0;
		$mail_summary = strtoupper($tr_data[3][0]);
		foreach($trackerData as $idx => $matchOption)
		{
			$tr_summary = strtoupper(Api\Mail::adaptSubjectForImport($matchOption['tr_summary']));
			$match_percent = 0;
			$similarity = similar_text($mail_summary, $tr_summary, $match_percent);

			if($match_percent >= 90 && $similarity > $best_similarity)
			{
				$best_similarity = $similarity;
				$best_match = $matchOption['tr_id'];
			}
		}
		return $best_match ?: 0;
	}

	/**
	 * prepares the content of an email to be imported as tracker
	 *
	 * @author Klaus Leithoff <kl@stylite.de>
	 * @param array $_addresses array of addresses
	 *	- array (email,name)
	 * @param string $_subject
	 * @param string $_message
	 * @param array $_attachments
	 * @param string $_ticket_id ticket id
	 * @param int $_queue optional param to pass queue
	 * @return array $content array for tracker_ui
	 */
	function prepare_import_mail($_addresses, $_subject, $_message, $_attachments, $_ticket_id, $_queue = 0)
	{
		// Plain-text tickets get a "[cid:...]" placeholder where an inline image was (left by the
		// mail body's HTML->text conversion), instead of an <img>. Unlike the HTML case, we can
		// swap in the attachment's name right away without needing to know its eventual WebDAV
		// path first, since it's no more than a plain-text label here, not a working link.
		if (!$this->htmledit && is_array($_attachments))
		{
			foreach ($_attachments as $attachment)
			{
				if (!empty($attachment['cid']) && !empty($attachment['name']))
				{
					$_message = preg_replace(
						'/\[cid:\s*'.preg_quote($attachment['cid'], '/').'\s*\]/i',
						'['.$attachment['name'].']',
						$_message
					);
				}
			}
		}

		// A plain "http://" external image would hit the viewing browser's own mixed-content
		// handling once the ticket is shown over https - tracker has no equivalent to mail's own
		// live "block external images"/https-upgrade display-time gate (Ui::image_proxy(), used by
		// mail's own message preview, mail/js/jmap.ts). Rewrite it the same way, but permanently
		// here, since converting a mail into a ticket is itself the decision that the images are
		// wanted (ticket #126501) - reading the same Ui::image_proxy() config means a hosting's own
		// override (eg. a real "https://proxy.egroupware.org/..." image proxy, not just the default
		// bare https upgrade) applies here too, not just in mail's own preview.
		if ($this->htmledit && is_string($_message) && $_message !== '')
		{
			$image_proxy = Ui::image_proxy();
			$_message = preg_replace_callback(
				'/(\bsrc=["\']|\burl\(|\bbackground=["\'])http:\/\//i',
				static function($matches) use ($image_proxy)
				{
					return $matches[1].$image_proxy;
				},
				$_message
			);
		}

		$emails = array();
		foreach((array)$_addresses as $address)
		{
			if (is_array($address) && isset($address['email']))
			{
				$emails[] =$address['email'];
			}
			else
			{
				$parsedAddresses = Api\Mail::parseAddressList($address);
				foreach($parsedAddresses as $i => $adr)
				{
					$emails[] = $adr->mailbox.'@'.$adr->host;
				}
			}
		}
		// An address can be given more than once, eg. a sender who also put themselves in Cc.
		// Keep the first spelling of each, compared case-insensitive, so it ends up in tr_cc once.
		$emails = array_values(array_intersect_key($emails, array_unique(array_map('strtolower', $emails))));

		$ticketId = $_ticket_id? $_ticket_id: $this->get_ticketId($_subject);
		//_debug_array('TickedId found:'.$ticketId);
		// we have to check if we know this ticket before proceeding
		if ($ticketId == 0)
		{
			$trackerentry = array_merge(
				$this->init(
					array(
						'tr_id'          => 0,
						'tr_tracker'     => $this->mailhandling[$_queue]['default_tracker'],
						'tr_cc'          => implode(',', $emails),
						'tr_summary'     => $_subject,
						'tr_description' => $_message
					)
				),
				array(
					// Clear creator, we determine it from email
					'tr_creator' => null,
					'referer'    => false,
					'popup'      => true,
					'link_to'    => array(
						'to_app' => 'tracker',
						'to_id'  => 0,
					),
				)
			);
			// find the addressbookentry to link with
			$addressbook = new Api\Contacts();
			$contacts = array();
			$filter = array();
			foreach($emails as $mailadr)
			{
				// for LDAP, AD or UCS, check if the email belongs to an account first
				if($GLOBALS['egw']->accounts->name2id($mailadr, 'account_email'))
				{
					$filter['owner'] = 0;
				}
				else
				{
					unset($filter['owner']);
				}
				$contacts = array_merge($contacts,(array)$addressbook->search(
					array(
						'email' => $mailadr,
						'email_home' => $mailadr
					), 'contact_id,contact_email,contact_email_home,egw_addressbook.account_id as account_id', '', '', '', false, 'OR', false, $filter, '', false
				)
				);
			}
			if (!$contacts || !is_array($contacts) || !is_array($contacts[0]))
			{
				$trackerentry['msg'] = lang('Attention: No Contact with address %1 found.',implode(', ',$emails));
				$trackerentry['tr_creator'] = $this->user;	// use current user as creator instead
			}
			else
			{
				// create as "ordinary" links and try to find/set the creator according to the sender (if it is a valid user to the all queues (tracker=0))
				foreach ($contacts as $contact)
				{
					Link::link('tracker',$trackerentry['link_to']['to_id'],'addressbook',(isset($contact['contact_id'])?$contact['contact_id']:$contact['id']));
					//error_log(__METHOD__.__LINE__.'linking ->'.array2string($trackerentry['link_to']['to_id']).' Status:'.$gg.': for'.(isset($contact['contact_id'])?$contact['contact_id']:$contact['id']));
					$staff = $this->get_staff($trackerentry['tr_tracker'] ?? $_queue, 0, 'usersANDtechnicians');
					if (empty($trackerentry['tr_creator'])&& $contact['account_id']>0)
					{
						$buff = explode(',',strtolower($trackerentry['tr_cc'])) ;
						unset($trackerentry['tr_cc']);
						foreach (array('email','email_home') as $k => $n)
						{
							if (!empty($contact[$n]) && !empty($buff))
							{
								$break = false;
								$cnt = count($buff);
								$i = 0;
								while ( $break == false )
								{
									$key = array_search(strtolower($contact[$n]),$buff);
									//_debug_array('found:'.$n.'->'.$key);
									if ($key !== false && isset($staff[$contact['account_id']]))
									{
										unset($buff[$key]);
										if (empty($trackerentry['tr_creator'])) $trackerentry['tr_creator'] = $contact['account_id'];
									}
									$i++;
									if ($key==false || $i>=$cnt) $break=true;
								}
							}
						}
						$trackerentry['tr_cc'] = implode(',',$buff);
					}
				}
				if (empty($trackerentry['tr_creator']))
				{
					$trackerentry['tr_creator']=$this->user;
				}
			}
		}
		else
		{
			// find the addressbookentry to idetify the reply creator
			$addressbook = new Api\Contacts();
			$contacts = array();
			$filter = array();
			foreach ($emails as $mailadr)
			{
				$contacts = array_merge($contacts,(array)$addressbook->search(
					array(
						'email' => $mailadr,
						'email_home' => $mailadr
					),'contact_id,contact_email,contact_email_home,egw_addressbook.account_id as account_id','','','',false,'OR',false,$filter,'',false));
			}
			$found= false;
			if (!$contacts || !is_array($contacts) || !is_array($contacts[0]))
			{
				$msg['reply_creator'] = $this->user;      // use current user as creator instead
			}
			else
			{
				$msg['reply_creator'] = $this->user;
				// try to find/set the creator according to the sender (if it is a valid user to the all queues (tracker=0))
				//error_log(__METHOD__.__LINE__.' Number of Contacts Found:'.count($contacts));
				foreach ($contacts as $contact)
				{
					if (empty($contact['account_id'])) continue;
					//error_log(__METHOD__.__LINE__.' Contact Found:'.array2string($contact));
					$staff = $this->get_staff(0,0,'usersANDtechnicians');
					//error_log(__METHOD__.__LINE__.array2string($staff));
					if ($found==false && $contact['account_id']>0)
					{
						foreach (array('email','email_home') as $k => $n)
						{
							if (!empty($contact[$n]))
							{
								// we found someone as staff, so we set it as current user
								if (isset($staff[$contact['account_id']]))
								{
									//error_log(__METHOD__.__LINE__.' ->'.$n.':'.array2string($contact));
									$msg['reply_creator'] = $contact['account_id'];
									$found = true;
								}
							}
						}
					}
				}
			}
			if($found===false) $msg['msg'] = lang('Attention: No Contact with address %1 found.',implode(', ',$emails));
			$this->read($ticketId);
			//echo "<p>data[tr_edit_mode]={$this->data['tr_edit_mode']}, this->htmledit=".array2string($this->htmledit)."</p>\n";
			// Ascii Replies are converted to html, if htmledit is disabled (default), we allways convert, as this detection is weak
			if (is_array($this->data['replies']))
			{
				foreach ($this->data['replies'] as &$reply)
				{
					if (!$this->htmledit || stripos($reply['reply_message'], '<br') === false && stripos($reply['reply_message'], '<p>') === false)
					{
						$reply['reply_message'] = nl2br(Api\Html::htmlspecialchars($reply['reply_message']));
					}
				}
			}
			$trackerentry = $this->data;
			$trackerentry['reply_message'] = $_message;
			$trackerentry['popup'] = true;
			$trackerentry['link_to'] = array(
				'to_app' => 'tracker',
				'to_id' => $ticketId
			);
			if (isset($msg['msg'])) $trackerentry['msg'] = $msg['msg'];
			if (isset($msg['reply_creator'])) $trackerentry['reply_creator'] = $msg['reply_creator'];
		}
		$queue = $_queue; // all; we use this, as we do not have a queue, when preparing a new ticket
		if (isset($trackerentry['tr_tracker']) && !empty($trackerentry['tr_tracker'])) $queue = $trackerentry['tr_tracker'];
		// since we only add replies for existing tickets, we do not mess with tr_cc in that case
		if($ticketId == 0 && (!isset($this->mailhandling[$_queue]['auto_cc']) || empty($this->mailhandling[$_queue]['auto_cc'])))
		{
			unset($trackerentry['tr_cc']);
		}
		if(is_array($_attachments))
		{
			foreach($_attachments as $attachment)
			{
				if($ticketId)
				{
					// Put it where it will be tied to the comment
					$attachment['name'] = 'comments/.new/' . $attachment['name'];
				}
				if($ticketId && $attachment['egw_data'])
				{
					Link::link('tracker',$trackerentry['link_to']['to_id'],array(array('app' => Link::DATA_APPNAME,'id'=>$attachment)));
				}
				else if($attachment['egw_data'])
				{
					Link::link('tracker',$trackerentry['link_to']['to_id'],Link::DATA_APPNAME,$attachment);
				}
				else if(is_readable($attachment['tmp_name']) ||
					(Vfs::is_readable($attachment['tmp_name']) && parse_url($attachment['tmp_name'], PHP_URL_SCHEME) === 'vfs'))
				{
					Link::link('tracker',$trackerentry['link_to']['to_id'],'file',$attachment);
				}
			}
		}
		return $trackerentry;
	}

	/**
	 * return SQL implementing filtering by date
	 *
	 * If the currently sorted column is a date, we filter by that date, otherwise
	 * we sort on tr_created
	 *
	 * @param string $name
	 * @param int &$start
	 * @param int &$end
	 * @param string &$column
	 * @return string
	 */
	function date_filter($name,&$start,&$end, $column = 'tr_created')
	{
		if(!$column ||
			// Just these columns
			!in_array($column, array('tr_created','tr_startdate','tr_duedate','tr_closed'))
			// Any date column
			//!in_array($column, tracker_egw_record::$types['date-time']))
		)
		{
			$column = 'tr_created';
		}
		switch(strtolower($name))
		{
			case 'overdue':
				$limit = $this->now - $this->overdue_days * 24*60*60;

				return "(tr_duedate IS NOT NULL and tr_duedate < {$this->now}
OR tr_duedate IS NULL AND
	CASE
		WHEN tr_modified IS NULL
		THEN
			tr_created < $limit
		ELSE
			tr_modified < $limit
	END
) ";

			case 'started':
				return "(tr_startdate IS NULL OR tr_startdate < {$this->now} )" ;

			case 'upcoming':
				return "(tr_startdate IS NOT NULL and tr_startdate > {$this->now} )";
		}
		return Api\DateTime::sql_filter($name, $start, $end, $column, $this->date_filters);
	}

	/**
	 * set fields readonly, depending on the rights the current user has on the actual tracker item
	 *
	 * @return array
	 */
	function readonlys_from_acl()
	{
		//echo "<p>uitracker::get_readonlys() is_admin(tracker={$this->data['tr_tracker']})=".$this->is_admin($this->data['tr_tracker']).", id={$this->data['tr_id']}, creator={$this->data['tr_creator']}, assigned={$this->data['tr_assigned']}, user=$this->user</p>\n";
		$readonlys = array();
		foreach((array)$this->field_acl as $name => $rigths)
		{
			$readonlys[$name] = !$rigths || !$this->check_rights($rigths, null, null, null, $name);
		}
		if ($this->customfields && $readonlys['customfields'])
		{
			foreach(array_keys($this->customfields) as $name)
			{
				$readonlys['#'.$name] = $readonlys['customfields'];
			}
		}
		return $readonlys;
	}

	/**
	 * Get a list of users with open tickets, either created or assigned.
	 *
	 * Limits the amount of checking to do for notifications by only getting users with
	 * tickets where the start date, due date or created + limit is within 4 days
	 *
	 * @return array of user IDs
	 */
	public function users_with_open_entries()
	{

		$users = array();

		$config_limit = $this->now - $this->overdue_days * 24*60*60;
		$four_days = 4 * 24*60*60;

		$where = array(
			'tr_status' => array_keys($this->get_tracker_stati(null, false)),
			Api\Db\SqlFragment::raw("(tr_duedate IS NOT NULL and ABS(tr_duedate - {$this->now}) < {$four_days}
OR tr_startdate IS NOT NULL AND ABS(tr_startdate - {$this->now}) < $four_days
OR tr_duedate IS NULL AND
    CASE
        WHEN tr_modified IS NULL
        THEN
            ABS(tr_created - $config_limit) < $four_days
        ELSE
            ABS(tr_modified - $config_limit) < $four_days
    END
                        ) "),
		);

		// Creator
		foreach($this->db->select(self::TRACKER_TABLE, array('DISTINCT tr_creator'),$where,__LINE__,__FILE__) as $user)
		{
			$users[] = $user['tr_creator'];
		}

		// Assigned
		foreach($this->db->select(
			self::ASSIGNEE_TABLE, array('DISTINCT tr_assigned'),$where,__LINE__,__FILE__,
			false, '',false,-1,
			'JOIN '.self::TRACKER_TABLE.' ON '.self::TRACKER_TABLE.'.tr_id = '.self::ASSIGNEE_TABLE.'.tr_id'
		) as $user)
		{
			$user = $user['tr_assigned'];
			if($user < 0) $user = $GLOBALS['egw']->accounts->members($user,true);
			$users[] = $user;
		}

		return array_unique($users);
	}


	/**
	 * Deal with files from Add comment tab
	 *
	 * @param Array $content
	 */
	protected function comment_files($tr_id, $reply_id, &$content = array())
	{
		$path = "/apps/tracker/{$tr_id}/comments/";

		// Get files.  Established tickets (should) let files go to VFS, we'll move them.
		$files = Api\Vfs::find(
				"{$path}.new/",
				array('type' => 'f', 'maxdepth' => 1)
			);
		if(count($files) && !$content['reply_message'])
		{
			// No comment makes no sense, add something then get that reply ID
			$content['reply_message'] = lang('File(s) added');
			$this->save();
			return $this->comment_files($tr_id, $this->data['replies'][0]['reply_id'], $this->data);
		}
		$comment = Api\Accounts::username($GLOBALS['egw_info']['user']['account_id']) . ' ' .
			Api\DateTime::to();
		foreach($files as $key => $file)
		{
			$file_name = is_array($file) && $file['name'] ? $file['name'] : Api\Vfs::basename($file);
			$file_path = is_array($file) ? ($file['tmp_name'] ? $file['tmp_name'] : $file['path']) : $file;
			$target = "$path{$reply_id}/{$file_name}";

			// Move to final destination
			Api\Vfs::rename($file_path, $target);

			// Comment with user and date
			$result = Api\Vfs::proppatch($target, array(array('name' => 'comment', 'val' => $comment)));
		}
		$this->remove_comment_dir($tr_id);
	}

	/**
	 * Empty and remove the 'Add comment' temporary directory
	 *
	 * @param int $tr_id
	 */
	protected function remove_comment_dir($tr_id)
	{
		$path = "/apps/tracker/{$tr_id}/comments/.new";
		if(!Api\Vfs::is_dir($path))
		{
			return;
		}
		$files = array_diff(Api\Vfs::scandir($path), array('.','..'));
		foreach ($files as $file) {
		  Api\Vfs::unlink("$path/$file");
		}
		Api\Vfs::rmdir($path);
	}
}