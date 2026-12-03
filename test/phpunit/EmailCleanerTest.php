<?php
/* Copyright (C) 2026 Braito <braito4@hotmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       test/phpunit/EmailCleanerTest.php
 * \ingroup    test
 * \brief      PHPUnit tests for deterministic email conversation context.
 */

global $conf,$user,$langs,$db,$mysoc;
if (!defined('NOREQUIREDB')) {
	define('NOREQUIREDB', '1');
}
require_once dirname(__FILE__).'/CommonClassTest.class.php';

// These unit tests need no database connection.
require_once DOL_DOCUMENT_ROOT.'/core/lib/functions.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/conf.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/db/Database.interface.php';
require_once DOL_DOCUMENT_ROOT.'/ai/lib/ai.lib.php';
require_once DOL_DOCUMENT_ROOT.'/ai/class/emailcleaner.class.php';

/**
 * Database test double completed with the prefix() method that the db drivers
 * provide but the Database interface does not declare.
 */
interface EmailCleanerTestDatabase extends Database
{
	/**
	 * Return the DB prefix
	 *
	 * @return string DB prefix
	 */
	public function prefix();
}

/**
 * Class for EmailCleaner context tests.
 *
 * @backupGlobals disabled
 * @backupStaticAttributes disabled
 */
class EmailCleanerTest extends CommonClassTest
{
	/** @var Conf|null Original configuration */
	private $savedConf;

	/** @var User|null Original user */
	private $savedUser;

	/**
	 * Isolate the logging configuration from the rest of the suite.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		global $conf, $user;
		$this->savedConf = $conf;
		$this->savedUser = $user;
		$conf = new Conf();
		$conf->entity = 2;
		$conf->global->AI_LOG_REQUESTS = 1;
		$user = (object) array('id' => 7);
	}

	/**
	 * Restore the suite configuration.
	 *
	 * @return void
	 */
	protected function tearDown(): void
	{
		global $conf, $user;
		$conf = $this->savedConf;
		$user = $this->savedUser;
	}

	/**
	 * Build a database double without opening a connection.
	 *
	 * @return Database|\PHPUnit\Framework\MockObject\MockObject
	 */
	private function createLogDatabase()
	{
		$db = $this->createMock(EmailCleanerTestDatabase::class);
		$db->method('prefix')->willReturn('llx_');
		$db->method('idate')->willReturn('2026-09-17 12:00:00');
		$db->method('escape')->willReturnCallback(function ($value) {
			return str_replace("'", "''", $value);
		});
		return $db;
	}

	/**
	 * Existing callers keep their return value and the normal payload limit.
	 *
	 * @return void
	 */
	public function testLegacyLoggerCallStillTruncatesPayloads()
	{
		global $user;
		$db = $this->createLogDatabase();
		$raw = 'START'.str_repeat('x', 61000).'END';
		$db->expects($this->once())->method('query')->willReturnCallback(function ($sql) {
			$this->assertStringNotContainsString('fk_actioncomm', $sql);
			$this->assertStringContainsString('[Truncated ', $sql);
			$this->assertStringContainsString('START', $sql);
			$this->assertStringContainsString('END', $sql);
			return true;
		});
		$this->assertSame(0, ai_log_request($db, $user, 'query', array('tool' => 'legacy'), 'provider', 0.0, 0.8, 'Success', '', $raw, $raw));
	}

	/**
	 * Linked output keeps complete JSON, escaped metadata and the inserted id.
	 *
	 * @return void
	 */
	public function testLoggerPreservesLinkedPayloadAndAuditMetadata()
	{
		global $user;
		$db = $this->createLogDatabase();
		$raw = json_encode(array('clean_body' => str_repeat('Résumé ', 10000)), JSON_UNESCAPED_UNICODE);
		$context = array(
			'fk_actioncomm' => 42,
			'input_hash' => "input'quoted",
			'output_hash' => hash('sha256', $raw),
			'security_hash' => 'security',
			'preserve_payloads' => true,
		);
		$db->expects($this->once())->method('query')->willReturnCallback(function ($sql) use ($raw, $context) {
			$this->assertStringContainsString('fk_actioncomm, input_hash, output_hash, security_hash', $sql);
			$this->assertStringContainsString("VALUES (2, '2026-09-17 12:00:00', 7,", $sql);
			$this->assertStringContainsString($raw, $sql);
			$this->assertStringNotContainsString('[Truncated', $sql);
			$this->assertStringContainsString(", 42, 'input''quoted', '".$context['output_hash']."', 'security'", $sql);
			return true;
		});
		$db->expects($this->once())->method('last_insert_id')->with('llx_ai_request_log')->willReturn(123);
		$logId = 0;
		$this->assertSame(0, ai_log_request($db, $user, 'query', array('tool' => 'email_cleaner'), 'fallback', 0.0, 0.8, 'Fallback', '', '{}', $raw, $context, $logId));
		$this->assertSame(123, $logId);
	}

	/**
	 * Disabled logging must never write, even when a caller supplies metadata.
	 *
	 * @return void
	 */
	public function testDisabledLoggerDoesNotWrite()
	{
		global $conf, $user;
		$conf->global->AI_LOG_REQUESTS = 0;
		$db = $this->createLogDatabase();
		$db->expects($this->never())->method('query');
		$db->expects($this->never())->method('last_insert_id');
		$logId = 99;
		$this->assertSame(0, ai_log_request($db, $user, 'query', array(), 'fallback', 0.0, 0.0, 'Fallback', '', '', '', array('fk_actioncomm' => 42), $logId));
		$this->assertSame(0, $logId);
	}

	/**
	 * A failed insert must not expose a previous insert id or render an HTML error.
	 *
	 * @return void
	 */
	public function testFailedLoggerDoesNotReturnStaleId()
	{
		global $user;
		$db = $this->createLogDatabase();
		$db->expects($this->once())->method('query')->willReturn(false);
		$db->method('lasterror')->willReturn('Storage unavailable');
		$db->expects($this->never())->method('last_insert_id');
		$logId = 99;
		$this->expectOutputString('');
		$this->assertSame(0, ai_log_request($db, $user, 'query', array(), 'fallback', 0.0, 0.0, 'Fallback', '', '', '', array(), $logId));
		$this->assertSame(0, $logId);
	}

	/**
	 * Optional metadata without an event must keep the foreign key nullable.
	 *
	 * @return void
	 */
	public function testLoggerAllowsMetadataWithoutEvent()
	{
		global $user;
		$db = $this->createLogDatabase();
		$db->expects($this->once())->method('query')->willReturnCallback(function ($sql) {
			$this->assertStringContainsString(", NULL, 'input', '', ''", $sql);
			return true;
		});
		$this->assertSame(0, ai_log_request($db, $user, 'query', array(), 'fallback', 0.0, 0.0, 'Fallback', '', '', '', array('input_hash' => 'input')));
	}


	/**
	 * Cases covering successful persistence, disabled logging and absent events.
	 *
	 * @return array<string,array{bool,int,string}>
	 */
	public function cleanerPersistenceCases()
	{
		return array(
			'linked' => array(true, 42, ''),
			'logging disabled' => array(false, 42, 'not_persisted_logging_disabled'),
			'no event' => array(true, 0, 'not_persisted_no_event'),
		);
	}

	/**
	 * Regex offsets remain byte offsets when messages contain UTF-8 characters.
	 *
	 * @return void
	 */
	public function testUtf8TextBeforeQuotedMessage()
	{
		$body = "Réponse reçue\n\n----- Original Message -----\nFrom: José <sender@example.test>\nSubject: État\n\nDéjà envoyé.";
		$this->assertSame('Réponse reçue', EmailCleaner::extractReplyOnlyTextBasic($body));
		$this->assertStringContainsString('Déjà envoyé.', EmailCleaner::extractQuotedThreadSnippetBasic($body));
		$this->assertSame('État reçu', EmailCleaner::extractHeaderFieldValue("From: José\nSubject: État reçu\nDate: Thursday", 'Subject'));
	}

	/**
	 * Preserve the author's own words, including replies between quoted questions.
	 *
	 * @return void
	 */
	public function testReplyTextExcludesQuotedRequests()
	{
		$cases = array(
			array("Both items are confirmed\r\n\r\n> Please confirm both items", 'Both items are confirmed'),
			array("> Please confirm both items", ''),
			array("> Both items?\nYes.\n> Which day?\nFriday.", "Yes.\nFriday."),
			array("On Tuesday, Renée wrote:\n> Please confirm both items\nBoth items are confirmed", 'Both items are confirmed'),
			array('<div>Both items are confirmed</div><div class="gmail_quote"><blockquote>Previous request</blockquote></div>', 'Both items are confirmed'),
			array('<blockquote>Previous request</blockquote><p>Both items are confirmed</p>', 'Both items are confirmed'),
			array("<div>Two.<br>\nBy Friday.</div>", "Two.\nBy Friday."),
			array('<div>Both items are confirmed</div><div id="divRplyFwdMsg">From: Ana</div><div>Previous request</div>', 'Both items are confirmed'),
			array("Both items are confirmed\nFrom: Ana\nSent: Tuesday\nPrevious request", 'Both items are confirmed'),
			array("From: Jordan\nWe can supply both items.", "From: Jordan\nWe can supply both items."),
			array(str_repeat('Item available. ', 300)."\n> Previous request", trim(str_repeat('Item available. ', 300))),
		);
		foreach ($cases as $case) {
			$this->assertSame($case[1], EmailCleaner::extractReplyOnlyTextBasic($case[0]));
		}
	}

	/** @return void */
	public function testReviewEvidenceUsesOnlyTheAuthoredReplyAndCitedPdfWords()
	{
		$handoff = array('handoff_version' => 'emailcleaner_v2', 'email' => array('message_id' => 'review@example.test'),
			'relevant_text' => array(array('type' => 'main_content', 'text' => "Sent Friday.\n> When will it ship?")),
			'conversation_context' => array('body_context' => array('reply_only' => 'Sent Friday.')),
			'pdf_attachments' => array(array('name' => 'statement.pdf'), array('name' => 'pending.pdf')));
		$words = array(array('Total', 10, 50, 60, 75), array('150', 72, 50, 104, 75));
		$layout = array('page_count' => 2, 'issues' => array(), 'pages' => array(
			array('page' => 1, 'lines' => array($words)), array('page' => 2, 'lines' => array($words))));
		$input = EmailCollector::prepareReviewEvidence($handoff, array($layout));
		$this->assertSame('Sent Friday.', $input['sources']['reply0']);
		$this->assertSame('Total 150', $input['sources']['pdf1.p1.l1']);
		$this->assertTrue($input['ocr_pending']);
		$this->assertSame(array('ocr_unavailable'), $input['pdf_documents'][1]['issues']);
		$span = array('source' => 'pdf1.p1.l1', 'first' => 1, 'last' => 1);
		$region = array('role' => 'Amount', 'sources' => array($span));
		$zones = EmailCollector::getReviewedPdfZones($input['pdf_locations'], array($region));
		$this->assertSame('150', $zones[0]['text']);
		$this->assertSame(array(72, 50, 104, 75), $zones[0]['bbox']);
		foreach (array(array($span, 'pdf1.p2.l1'), array(array_merge($span, array('last' => 2)))) as $invalid) {
			try {
				EmailCollector::getReviewedPdfZones($input['pdf_locations'], array(array('role' => 'Amount', 'sources' => $invalid)));
				$this->fail('Invalid PDF region was accepted');
			} catch (UnexpectedValueException $e) {
				$this->assertStringContainsString('Invalid PDF', $e->getMessage());
			}
		}
		$handoff['conversation_context']['body_context']['reply_only'] = null;
		unset($handoff['pdf_attachments']);
		$this->expectException(InvalidArgumentException::class);
		EmailCollector::prepareReviewEvidence($handoff);
	}

	/** @return void */
	public function testRelevantTextPreservesConditionsAndOmitsOnlyLiteralNoise()
	{
		$body = "Good morning,\nBoth items are confirmed.\n-- \nAlex Smith\nsales@example.test\n\nIn May the service is unavailable.\nFrom: 15 May, the fee is 25 EUR.\nCan you confirm?\n> The fee was 20 EUR.";
		$segments = array(array('type' => 'greeting', 'text' => 'Good morning,'),
			array('type' => 'signature', 'text' => "--\nAlex Smith"), array('type' => 'system_noise', 'text' => 'the fee is 25 EUR.'));
		$text = EmailCleaner::cleanRelevantText($body, $segments, 'Alex Smith <sales@example.test>');
		$this->assertSame("Both items are confirmed.\n\nIn May the service is unavailable.\nFrom: 15 May, the fee is 25 EUR.\nCan you confirm?", $text);
		$this->assertSame('', EmailCleaner::cleanRelevantText("Automatic footer\n> Earlier text", array(array('type' => 'legal_disclaimer', 'text' => 'Automatic footer'))));
		$this->assertSame('Declined', EmailCleaner::cleanRelevantText("-- \nDeclined"));
		$long = str_repeat("Item confirmed.\n", 600).'The last item is still pending.';
		$this->assertSame($long, EmailCleaner::cleanRelevantText($long));
		$handoff = array('handoff_version' => 'emailcleaner_v2', 'email' => array('message_id' => 'legacy@example.test'),
			'conversation_context' => array('body_context' => array('reply_only' => "First fact.\nSignature\nSecond fact.")),
			'relevant_text' => array(array('type' => 'main_content', 'text' => "First fact.\nSecond fact.")));
		$this->assertSame(array('reply0' => "First fact.\nSecond fact."), EmailCollector::prepareReviewEvidence($handoff)['sources']);
		$handoff['conversation_context']['body_context']['reply_only'] = "First fact.\nUnavailable.\nSignature\nSecond fact.";
		$handoff['relevant_text'][0]['text'] = "First fact.\navailable.\nUnverified paraphrase.\nSecond fact.";
		$this->assertSame(array('reply0' => "First fact.\nSecond fact."), EmailCollector::prepareReviewEvidence($handoff)['sources']);
		$handoff['relevant_text'][0]['text'] = '';
		$this->expectException(InvalidArgumentException::class);
		EmailCollector::prepareReviewEvidence($handoff);
	}

	/**
	 * A direct parent already present in References must only count once.
	 *
	 * @return void
	 */
	public function testMessageIdLineageIsUnique()
	{
		$references = EmailCleaner::normalizeMessageIdList(array('<root@example.test>', '<parent@example.test>'));
		$ancestors = EmailCleaner::normalizeMessageIdList(array_merge($references, array('<parent@example.test>')));

		$this->assertSame(array('root@example.test', 'parent@example.test'), $ancestors);
		$this->assertSame(
			EmailCleaner::buildThreadKey('first@example.test', '', array('root@example.test')),
			EmailCleaner::buildThreadKey('later@example.test', 'parent@example.test', array('root@example.test', 'parent@example.test'))
		);
	}

	/**
	 * Quoted messages must remain distinct timeline entries.
	 *
	 * @return void
	 */
	public function testQuotedMessagesBuildTechnicalTimeline()
	{
		$body = <<<'EMAIL'
Current answer

----- Original Message -----
From: Agency <agency@example.test>
Sent: Wednesday, 22 July 2026 10:00
Subject: Re: Request 123
Message-ID: <agency-2@example.test>
In-Reply-To: <supplier-1@example.test>
References: <root@example.test> <supplier-1@example.test>

Please proceed.

----- Original Message -----
From: Supplier <supplier@example.test>
Sent: Tuesday, 21 July 2026 09:00
Subject: Re: Request 123
Message-ID: <supplier-1@example.test>
References: <root@example.test>

Previous response.
EMAIL;

		$scope = EmailCleaner::buildMessageScopesBasic(
			$body,
			'Re: Request 123',
			'Supplier <supplier@example.test>',
			'Thu, 23 Jul 2026 08:00:00 +0200',
			'current@example.test',
			'agency-2@example.test',
			array('root@example.test', 'supplier-1@example.test', 'agency-2@example.test')
		);

		$this->assertSame('Current answer', $scope['reply_only']);
		$this->assertCount(2, $scope['quoted_blocks']);
		$this->assertCount(3, $scope['timeline']);
		$this->assertSame('agency-2@example.test', $scope['timeline'][1]['message_id']);
		$this->assertSame('supplier-1@example.test', $scope['timeline'][2]['message_id']);
	}
}
