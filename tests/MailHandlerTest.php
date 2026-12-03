<?php
/**
 * EGroupware Tracker - tests for tracker_mailhandler's Api\Mail-touching methods
 *
 * @link http://www.egroupware.org
 * @package tracker
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\Tracker;

require_once realpath(__DIR__ . '/../../api/tests/AppTest.php');    // Application test base

use EGroupware\Api;
use EGroupware\Api\AppTest;
use EGroupware\Api\Mail;

/**
 * Mail::get_mailcontent() is called as $mailClass::get_mailcontent(...) - a static call
 * dispatched via late static binding on whatever object is passed in. PHPUnit 12's mock
 * objects explicitly refuse static calls ("Static method ... cannot be invoked on mock
 * object"), so a PHPUnit mock can't be used for that one code path - a real (trivial)
 * subclass is needed instead, giving get_mailcontent() a genuine Mail-typed $mailClass to
 * dispatch onto while still fully controlling what each instance method returns.
 */
class MailHandlerTestDouble extends Mail
{
	public array $sortedHeaders = [];
	public array $headerData = [];
	public array $bodyParts = [];
	public array $attachments = [];
	public bool $sentFolder = false;
	public array $flagCalls = [];

	public function __construct() {}

	function getHeaders($_folderName, $_startMessage, $_numberOfMessages, $_sort, $_reverse, $_filter,
		$_thisUIDOnly = null, $_cacheResult = true, $_fetchPreviews = false)
	{
		return ['header' => [0 => $this->sortedHeaders]];
	}

	function decode_subject($_string, $decode = true)
	{
		return $_string;
	}

	function getMessageHeader($_uid, $_partID = '', $decode = false, $preserveUnSeen = false, $_folder = '', ?string $_accountId = null)
	{
		return $this->headerData;
	}

	function getMessageBody($_uid, $_htmlOptions = '', $_partID = null, ?\Horde_Mime_Part $_structure = null,
		$_preserveSeen = false, $_folder = '', &$calendar_part = null, ?bool $output_no_body = true, ?string $_accountId = null)
	{
		return $this->bodyParts;
	}

	function getMessageAttachments($_uid, $_partID = null, ?\Horde_Mime_Part $_structure = null,
		$fetchEmbeddedImages = true, $fetchTextCalendar = false, $resolveTNEF = true, $_folder = '', ?string $_accountId = null)
	{
		return $this->attachments;
	}

	function isSentFolder($_folderName, $_checkexistance = true, $_exactMatch = false)
	{
		return $this->sentFolder;
	}

	function flagMessages($_flag, $_messageUID, $_folder = null, ?string $_folderID = null)
	{
		$this->flagCalls[] = [$_flag, $_messageUID, $_folder];
		return true;
	}
}

/**
 * tracker_mailhandler::check_mail()/process_message2()/is_automail2()/forward_message2()
 * previously had zero test coverage - the real IMAP fetch/parse/ticket-creation pipeline
 * that turns incoming mail into tracker tickets. process_message2()/is_automail2()/
 * forward_message2() already take the mail connection ($mailobject) as an explicit
 * parameter rather than creating it internally, so they can be exercised directly against
 * a PHPUnit mock of EGroupware\Api\Mail - no real IMAP server needed. Mail::get_mailcontent()
 * is a static method, but dispatches to $mailClass->getMessageHeader()/getMessageBody()/
 * getMessageAttachments()/isSentFolder() dynamically on whatever object is passed in, so
 * mocking those instance methods exercises the real content-assembly logic too.
 *
 * Deliberately does NOT create new accounts via admin_cmd_edit_user() (unlike
 * MailImportTest) - that call triggers a real AD-sync hook on this instance, which fails
 * without a reachable LDAP server, and is unrelated to what's under test here.
 */
class MailHandlerTest extends AppTest
{
	/** @var \tracker_mailhandler */
	protected $handler;

	protected function setUp() : void
	{
		parent::setUp();

		$this->handler = new \tracker_mailhandler([]);
	}

	private function mockMailbox() : Mail
	{
		return $this->getMockBuilder(Mail::class)
			->disableOriginalConstructor()
			->getMock();
	}

	private function headerFlags(array $overrides = []) : array
	{
		return array_merge([
			'subject'  => 'Trouble with the widget',
			'deleted'  => false,
			'seen'     => false,
			'recent'   => true,
			'answered' => false,
			'draft'    => false,
			'date'     => '2026-08-01 12:00:00',
		], $overrides);
	}

	// --- process_message2(): the flag guard at the top must skip without touching content ---

	public function testProcessMessageSkipsSeenMessage()
	{
		$mailobject = $this->mockMailbox();
		$mailobject->method('getHeaders')->willReturn(['header' => [0 => $this->headerFlags(['seen' => true])]]);
		$mailobject->method('decode_subject')->willReturnArgument(0);
		$mailobject->expects($this->never())->method('flagMessages');
		$mailobject->expects($this->never())->method('getMessageBody');

		$this->handler->mailhandling[0] = [];
		$this->assertFalse($this->handler->process_message2($mailobject, 42, 'INBOX', 0));
	}

	public function testProcessMessageSkipsDeletedMessage()
	{
		$mailobject = $this->mockMailbox();
		$mailobject->method('getHeaders')->willReturn(['header' => [0 => $this->headerFlags(['deleted' => true])]]);
		$mailobject->method('decode_subject')->willReturnArgument(0);
		$mailobject->expects($this->never())->method('flagMessages');

		$this->handler->mailhandling[0] = [];
		$this->assertFalse($this->handler->process_message2($mailobject, 42, 'INBOX', 0));
	}

	public function testProcessMessageSkipsDraftMessage()
	{
		$mailobject = $this->mockMailbox();
		$mailobject->method('getHeaders')->willReturn(['header' => [0 => $this->headerFlags(['draft' => true])]]);
		$mailobject->method('decode_subject')->willReturnArgument(0);
		$mailobject->expects($this->never())->method('flagMessages');

		$this->handler->mailhandling[0] = [];
		$this->assertFalse($this->handler->process_message2($mailobject, 42, 'INBOX', 0));
	}

	/**
	 * An unseen message from a sender that matches no known account/contact exercises the
	 * full content-fetch pipeline (Mail::get_mailcontent()'s static dispatch onto the mocked
	 * getMessageHeader()/getMessageBody()/getMessageAttachments()/isSentFolder(), then
	 * prepare_import_mail()) without needing a real, persisted ticket - 'ignore' mode means
	 * no ticket gets created, but everything up to that decision must run correctly first.
	 */
	public function testProcessMessageIgnoresUnrecognizedSender()
	{
		$subject = 'Trouble with the widget - unit test ' . uniqid();
		$mailobject = new MailHandlerTestDouble();
		$mailobject->sortedHeaders = $this->headerFlags(['subject' => $subject]);
		$mailobject->headerData = [
			'FROM'    => 'Nobody Known <definitely-not-a-known-sender@example.invalid>',
			'SUBJECT' => $subject,
		];
		$mailobject->bodyParts = [
			['mimeType' => 'text/plain', 'charSet' => 'utf-8', 'body' => 'The widget stopped spinning.'],
		];

		$this->handler->mailhandling[0] = [
			'default_tracker'    => 1,
			'unrecognized_mails' => 'ignore',
		];

		$this->assertFalse($this->handler->process_message2($mailobject, 42, 'INBOX', 0));
		// flagged as seen before the unrecognized-sender check runs, regardless of outcome
		$this->assertSame([['seen', 42, 'INBOX']], $mailobject->flagCalls);
	}

	// --- is_automail2(): bounce/autoreply detection (previously completely non-functional -
	// see the commit message for the $msgHeader/$msgHeaders and $_folderName bugs this fixed) ---

	public function testIsAutomail2DetectsBounceAndDeletes()
	{
		$mailobject = $this->mockMailbox();
		$mailobject->expects($this->once())->method('deleteMessages')->with(99, 'INBOX', 'move_to_trash');

		$this->handler->mailhandling[0]['bounces'] = 'delete';
		$headers = ['FROM' => 'Mailer-Daemon@example.com'];

		$this->assertTrue($this->handler->is_automail2($mailobject, 99, 'Undeliverable', $headers, 0, 'INBOX'));
	}

	public function testIsAutomail2DetectsBounceIgnoreModeDoesNotDelete()
	{
		$mailobject = $this->mockMailbox();
		$mailobject->expects($this->never())->method('deleteMessages');

		$this->handler->mailhandling[0]['bounces'] = 'ignore';
		$headers = ['FROM' => 'Mailer-Daemon@example.com'];

		$this->assertTrue($this->handler->is_automail2($mailobject, 99, 'Undeliverable', $headers, 0, 'INBOX'));
	}

	public function testIsAutomail2DetectsAutoreplyDeleteMode()
	{
		$mailobject = $this->mockMailbox();
		$mailobject->expects($this->once())->method('deleteMessages')->with(100, 'INBOX', 'move_to_trash');

		$this->handler->mailhandling[0]['autoreplies'] = 'delete';
		$headers = ['FROM' => 'someone@example.com', 'SUBJECT' => 'Out of Office'];

		$this->assertTrue($this->handler->is_automail2($mailobject, 100, 'Out of Office', $headers, 0, 'INBOX'));
	}

	/**
	 * 'process' mode for autoreplies means "treat as a normal message" - is_automail2()
	 * returns false so process_message2() continues as if it were not an automail.
	 */
	public function testIsAutomail2DetectsAutoreplyProcessMode()
	{
		$mailobject = $this->mockMailbox();
		$mailobject->expects($this->never())->method('deleteMessages');

		$this->handler->mailhandling[0]['autoreplies'] = 'process';
		$headers = ['FROM' => 'someone@example.com', 'SUBJECT' => 'Autoreply: got your message'];

		$this->assertFalse($this->handler->is_automail2($mailobject, 101, 'Autoreply: got your message', $headers, 0, 'INBOX'));
	}

	public function testIsAutomail2OrdinaryMessageIsNotAutomail()
	{
		$mailobject = $this->mockMailbox();
		$mailobject->expects($this->never())->method('deleteMessages');

		$headers = ['FROM' => 'colleague@example.com'];

		$this->assertFalse((bool)$this->handler->is_automail2($mailobject, 102, 'Trouble with the widget', $headers, 0, 'INBOX'));
	}

	// --- forward_message2() ---

	public function testForwardMessage2Success()
	{
		$mailobject = $this->mockMailbox();
		$mailobject->expects($this->once())->method('getMessageRawBody')
			->with(55, '', 'INBOX')
			->willReturn("From: someone@example.com\r\nSubject: test\r\n\r\nbody");

		$smtpMail = $this->getMockBuilder(Api\Mailer::class)->disableOriginalConstructor()->getMock();
		$smtpMail->expects($this->once())->method('addStringAttachment')
			->with($this->stringContains('Subject: test'), 'Original subject', 'message/rfc822');
		$smtpMail->method('send')->willReturn(true);

		$this->handler->smtpMail = $smtpMail;
		$this->handler->mailhandling[0] = ['forward_to' => 'forward-target@example.com', 'folder' => 'INBOX'];

		$this->assertTrue($this->handler->forward_message2($mailobject, 55, 'Original subject', 'unrecognized sender', 0));
	}

	public function testForwardMessage2FailureReturnsFalse()
	{
		$mailobject = $this->mockMailbox();
		$mailobject->method('getMessageRawBody')->willReturn('raw bytes');

		$smtpMail = $this->getMockBuilder(Api\Mailer::class)->disableOriginalConstructor()->getMock();
		$smtpMail->method('send')->willReturn(false);

		$this->handler->smtpMail = $smtpMail;
		$this->handler->mailhandling[0] = ['forward_to' => 'forward-target@example.com', 'folder' => 'INBOX'];

		$this->assertFalse($this->handler->forward_message2($mailobject, 56, 'Original subject', 'unrecognized sender', 0));
	}

	// --- extract_latestReply(): strip the quoted original ticket notification from a reply ---

	/**
	 * Regression test for ticket #124401: a reply sent from an iPhone came back as an EMPTY
	 * comment - only the mail-header block mailheaderhandling separately prepends survived, the
	 * user's actual reply text was gone.
	 *
	 * Root cause: the previous implementation split the body into an array by real line breaks,
	 * found the "-----original message-----" marker EGroupware's own outgoing notification
	 * embeds ahead of the quoted content, then looked for the next line matching "^>" or
	 * "</blockquote>" to know where to stop deleting. iPhone Mail's HTML export commonly has
	 * few or no real line breaks at all, so the marker and the reply text end up on the exact
	 * same split "line" as the "</blockquote>" that closes the quote - the deletion range then
	 * collapses to zero-length, and the code fell through to unconditionally deleting that one
	 * line outright, taking the reply text down with the quote.
	 *
	 * This constructs that exact shape: a multi-line mail-header block (real line breaks, as
	 * mailheaderhandling produces) followed by a single unbroken "line" containing the reply
	 * text, the marker, and the quoted content all run together with plain spaces instead of
	 * line breaks - the failure mode is not specific to any one of those pieces, it is the
	 * "marker and reply text on the same split line" shape itself. Fixture data below is
	 * synthetic, not the real reporter's details/message.
	 */
	public function testExtractLatestReplyKeepsReplyTextWithNoLineBreaksAroundMarker() : void
	{
		$headerBlock = implode("\n", [
			'--------------------------------------------------------',
			'Subject: Re: Test-System #999999: Sample ticket subject',
			'From: "Test Reporter" [reporter@example.invalid]',
			'To: tracker@example.invalid',
			'Date: Tue, 15 Sep 2026 14:38:37 +0200',
			'--------------------------------------------------------',
		]);
		$replyText = 'Sure, will look into it once back at my desk. Sent from my iPhone Am 15.09.2026 um 13:38 schrieb Support Team:';
		$quotedOriginal = '-----original message----- Ticket modified by EGroupware, Test Agent at 15.09.2026 14:38 Test-System </blockquote>';
		$mailBody = $headerBlock."\n".$replyText.' '.$quotedOriginal;

		$result = $this->handler->extract_latestReply($mailBody);

		$this->assertStringContainsString('Sure, will look into it once back at my desk', $result,
			'The user\'s actual reply text was stripped along with the quoted original');
		$this->assertStringNotContainsString('Ticket modified by EGroupware', $result,
			'The quoted original ticket notification should have been stripped');
	}

	/**
	 * The normal, previously-working case (a properly line-wrapped plain-text reply, eg. from a
	 * desktop mail client), followed by the "-----original message-----" marker on its own
	 * line, followed by ">"-quoted original content. Must still work after the fix for the
	 * no-line-breaks case above.
	 */
	public function testExtractLatestReplyStripsWellFormedMultiLineQuote() : void
	{
		$mailBody = implode("\n", [
			'I spent the whole day fighting various oddities and had to reload',
			'eGroupware several times as a result.',
			'',
			'-----original message-----',
			'> Ticket modified by EGroupware, Test Agent at 15.09.2026 14:38',
			'> Test-System',
		]);

		$result = $this->handler->extract_latestReply($mailBody);

		$this->assertStringContainsString('I spent the whole day fighting', $result);
		$this->assertStringNotContainsString('Ticket modified by EGroupware', $result);
	}

	/**
	 * No marker at all (eg. the user deleted the quoted content, or it was never added) -
	 * the body must be returned unchanged rather than mangled.
	 */
	public function testExtractLatestReplyNoMarkerReturnsBodyUnchanged() : void
	{
		$mailBody = "Just a plain reply with no quoted content at all.";

		$this->assertSame($mailBody, $this->handler->extract_latestReply($mailBody));
	}
}
