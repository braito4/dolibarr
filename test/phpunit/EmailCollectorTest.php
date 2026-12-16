<?php
/* Copyright (C) 2010 Laurent Destailleur  <eldy@users.sourceforge.net>
 * Copyright (C) 2023 Alexandre Janniaux   <alexandre.janniaux@gmail.com>
 * Copyright (C) 2024       Frédéric France         <frederic.france@free.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 * or see https://www.gnu.org/
 */

/**
 *      \file       test/phpunit/EmailCollectorTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test
 *      \remarks    To run this script as CLI:  phpunit filename.php
 */

global $conf,$user,$langs,$db,$mysoc;
//define('TEST_DB_FORCE_TYPE','mysql');	// This is to force using mysql driver
//require_once 'PHPUnit/Autoload.php';
require_once dirname(__FILE__).'/CommonClassTest.class.php';
require_once dirname(__FILE__).'/../../htdocs/emailcollector/class/emailcollector.class.php';

if (empty($user->id)) {
	print "Load permissions for admin user nb 1\n";
	$user->fetch(1);
	$user->loadRights();
}
$conf->global->MAIN_DISABLE_ALL_MAILS = 1;




/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 * @phan-file-suppress PhanDeprecatedFunctionInternal
 * @phan-file-suppress PhanPluginUnknownObjectMethodCall
 * @phan-file-suppress PhanTypeMismatchReturn
 * @phan-file-suppress PhanTypeMismatchReturnProbablyReal
 * @phan-file-suppress PhanUndeclaredClass
 * @phan-file-suppress PhanUndeclaredExtendedClass
 * @phan-file-suppress PhanUndeclaredMethod
 * @phan-file-suppress PhanUndeclaredProperty
 * @phan-file-suppress PhanUndeclaredStaticMethod
 */
class EmailCollectorTest extends CommonClassTest
{
	/**
	 * testEmailCollectorCreate
	 *
	 * @return	void
	 */
	public function testEmailCollectorCreate()
	{
		global $conf,$user,$langs,$db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$langs->load("main");

		// Create supplier order with a too low quantity
		$localobject = new EmailCollector($db);
		$localobject->initAsSpecimen();         // Init a specimen with lines

		$this->filters = array();

		$this->actions = array();

		$result = $localobject->create($user);
		print __METHOD__." result=".$result."\n";
		$this->assertGreaterThan(0, $result, "Error on test EmailCollector create: ".$localobject->error.' '.join(',', $localobject->errors));

		return $result;
	}


	/**
	 * testEmailCollectorFetch
	 *
	 * @param   int $id     Id of supplier order
	 * @return  void
	 *
	 * @depends testEmailCollectorCreate
	 * The depends says test is run only if previous is ok
	 */
	public function testEmailCollectorFetch($id)
	{
		global $conf,$user,$langs,$db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$localobject = new EmailCollector($db);
		$result = $localobject->fetch($id);

		print __METHOD__." id=".$id." result=".$result."\n";
		$this->assertLessThan($result, 0);
		return $localobject;
	}

	/**
	 * testEmailCollectorOther
	 *
	 * @param   EmailCollector $localobject     EmailCollector
	 * @return  void
	 *
	 * @depends testEmailCollectorFetch
	 * The depends says test is run only if previous is ok
	 */
	public function testEmailCollectorCollect($localobject)
	{
		global $conf,$user,$langs,$db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$result = $localobject->getConnectStringIMAP();
		print __METHOD__." id=".$localobject->id." result=".$result."\n";
		$this->assertEquals('{localhost:993/service=imap/ssl/novalidate-cert}', $result, 'Error in getConnectStringIMAP '.$localobject->error);

		return $localobject->id;
	}

	/**
	 * testEmailCollectorExtractBodyKeepsUtf8
	 *
	 * @return  void
	 */
	public function testEmailCollectorExtractBodyKeepsUtf8()
	{
		global $conf,$user,$langs,$db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$localobject = new EmailCollector($db);
		$object = new stdClass();
		$object->element = 'societe';
		$object->name = '';
		$object->array_options = array();

		$messagetext = "ThirdpartyName: Günni GmbH\nContactName: Günni Pfannenstiel\n";
		$operationslog = '';
		$args = array(&$object, 'name=EXTRACT:BODY:^ThirdpartyName:\s*([^\r\n]+)', $messagetext, '', '', &$operationslog);
		$result = self::callMethod($localobject, 'overwritePropertiesOfObject', $args);

		$this->assertSame(0, $result);
		$this->assertSame('Günni GmbH', $object->name);
	}

	/**
	 * Keep inline replies while dropping quoted text from plain and HTML messages.
	 *
	 * @return void
	 */
	public function testAuthoredReplyKeepsTheSendersOwnWords()
	{
		$body = "Both dates are confirmed.\n> Can you confirm the dates?\nUse the side entrance.";
		$this->assertSame("Both dates are confirmed.\nUse the side entrance.", EmailCollector::extractReplyOnlyTextBasic($body));
		$this->assertSame('Please keep the literal <div> tag.', EmailCollector::extractReplyOnlyTextBasic('Please keep the literal <div> tag.'));
		$this->assertSame('', EmailCollector::extractReplyOnlyTextBasic('> Previous request'));
		$html = '<div>Both dates are confirmed.</div><blockquote>Previous request</blockquote><div>Use the side entrance.</div>';
		$this->assertSame("Both dates are confirmed.\nUse the side entrance.", EmailCollector::extractReplyOnlyTextBasic($html, true));
	}

	/**
	 * @return void
	 */
	public function testThreadHeadersSelectOneDirectParent()
	{
		$header = "Message-ID: <Me@example.test>\r\niN-rEpLy-to: <Earlier@example.test>\r\nReferences: <Root@example.test>\r\n\t<Latest@example.test>";
		$t = EmailCollector::getThreadingFromHeader($header."\r\n\r\nIn-Reply-To: <Body@example.test>");
		$this->assertSame('Me@example.test', $t['message_id']);
		$this->assertSame('Earlier@example.test', $t['parent_message_id']);
		$this->assertSame(array('Root@example.test', 'Latest@example.test'), $t['references']);
		$this->assertSame('direct_reply', $t['link_type']);
		$this->assertSame(array('Root@example.test', 'Latest@example.test', 'Earlier@example.test'), $t['ancestor_message_ids']);
		$this->assertSame('rfc822:'.hash('sha256', 'Root@example.test'), $t['thread_key']);
		$this->assertSame('unresolved', EmailCollector::getThreadingFromHeader("In-Reply-To: <a@example.test> <b@example.test>")['link_type']);
		$this->assertSame('Latest@example.test', EmailCollector::getThreadingFromHeader("References: <Root@example.test> <Latest@example.test>")['parent_message_id']);
		$this->assertSame(null, EmailCollector::getThreadingFromHeader($header."\r\nIn-Reply-To: <Other@example.test>")['parent_message_id']);
		$this->assertSame(null, EmailCollector::getThreadingFromHeader("In-Reply-To: <a@example.test> <b@example.test>\nReferences: <a@example.test>")['parent_message_id']);
		$this->assertSame(null, EmailCollector::getThreadingFromHeader("Message-ID: <me@example.test>\nIn-Reply-To: <me@example.test>")['parent_message_id']);
		$this->assertSame(null, EmailCollector::getThreadingFromHeader("References: <Root@example.test> invalid")['parent_message_id']);
		$this->assertSame(null, EmailCollector::getThreadingFromHeader($header."\r\nMessage-ID: <Other@example.test>", 'Me@example.test')['message_id']);
	}

	/**
	 * @return void
	 */
	public function testCollectedThreadUsesAUniqueVisibleEventInTheSameContext()
	{
		global $conf, $db, $user;
		require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
		$collector = new EmailCollector($db);
		$tag = uniqid('thread-');
		$root = $tag.'@example.test';
		$thread = EmailCollector::getThreadingFromHeader("Message-ID: <child-".$root.">\nIn-Reply-To: <".$root.">");
		$db->begin();
		try {
			$ids = array();
			foreach (array($root, 'child-'.$root, $root) as $i => $mid) {
				$event = new ActionComm($db);
				$event->type_code = 'AC_OTH_AUTO';
				$event->code = 'AC_EMAIL_IN';
				$event->userownerid = $user->id;
				$event->datep = dol_now();
				$event->label = 'Collected message';
				$event->email_msgid = '<'.$mid.'>';
				if ($i === 1) {
					$event->extraparams = array('email_parent_event_id' => (string) $ids[0]);
				}
				$ids[] = $event->create($user);
				$this->assertGreaterThan(0, $event->id);
				$t = $collector->getCollectedThreadContext($thread, $user, 0, '', 0);
				$this->assertSame($i > 0 ? $ids[1] : null, $t['event_id']);
				$this->assertSame($i === 2 ? null : $ids[0], $t['parent_event_id']);
				$other = $collector->getCollectedThreadContext($thread, $user, 0, 'project', 42);
				$this->assertSame(null, $other['parent_event_id']);
				$this->assertSame(null, $other['event_id']);
				$project = $collector->getCollectedThreadContext($thread, $user, 0, '', 0, 42);
				$this->assertNull($project['event_id']);
				$this->assertNull($project['parent_event_id']);
				$hidden = $collector->getCollectedThreadContext($thread, new User($db), 0, '', 0);
				$this->assertSame(null, $hidden['event_id']);
				$this->assertSame(null, $hidden['parent_event_id']);
			}
		} finally {
			$db->rollback();
		}
	}

	/**
	 * Two discussions about one proposal. The last reply concerns a product, even though
	 * the latest message asks for approval of the entire proposal.
	 *
	 * @return void
	 */
	public function testCollectDirectRepliesWithoutChangingAgendaRecurrence()
	{
		global $conf, $db, $user;
		if (!function_exists('imap_open')) {
			$this->markTestSkipped('Requires the native IMAP extension');
		}

		require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
		$oldconf = $conf;
		$conf = clone $this->savconf;
		$conf->global = clone $conf->global;
		$conf->global->MAIN_IMAP_USE_PHPIMAP = 0;
		$conf->global->MAIL_DISABLE_UTF7_ENCODE_OF_DIR = 1;
		$conf->global->EMAILCOLLECTOR_MAX_EMAIL_SIZE = 0;
		$db->begin();
		try {
			$customer = new Societe($db);
			$customer->name = uniqid('Proposal test ');
			$customer->client = 1;
			$this->assertGreaterThan(0, $customer->create($user), $customer->errorsToString());
			$proposal = new Propal($db);
			$proposal->socid = $customer->id;
			$proposal->date = dol_now();
			$this->assertGreaterThan(0, $proposal->create($user), $proposal->errorsToString());

			$tag = uniqid('proposal-');
			$parents = array(1 => 0, 2 => 1, 3 => 2, 4 => 0, 5 => 4, 6 => 1, 7 => 5);
			$texts = array(
				1 => 'Here is quotation Q-42.',
				2 => 'Can you extend it until Friday?',
				3 => 'Yes, it is valid until Friday.',
				4 => 'Is the desk on line 3 available in oak?',
				5 => 'Shall I change line 3 to oak?',
				6 => 'Do you approve the full quotation?',
				7 => 'Yes, please.',
			);
			$messages = array();
			foreach ($parents as $number => $parent) {
				$headers = array(
					'From sender@example.test Mon Jan  1 10:00:0'.$number.' 2001',
					'Date: Mon, 1 Jan 2001 10:00:0'.$number.' +0000',
					'From: sender@example.test',
					'To: sales+pro'.$proposal->id.'@example.test',
					'Subject: Proposal Q-42',
					'Message-ID: <'.$tag.$number.'@example.test>',
				);
				if ($number === 3) {
					$headers[] = 'References: <'.$tag.'1@example.test> <'.$tag.'2@example.test>';
				} elseif ($parent) {
					$headers[] = 'In-Reply-To: <'.$tag.$parent.'@example.test>';
				}
				$headers[] = 'Content-Type: text/plain; charset=UTF-8';
				$body = $texts[$number].($parent ? "\n> ".$texts[$parent] : '');
				$messages[] = implode("\n", $headers)."\n\n".$body."\n\n";
			}

			$ids = array();
			for ($pass = 0; $pass < 2; $pass++) {
				$file = tmpfile();
				fwrite($file, implode('', $messages));
				fflush($file);
				$metadata = stream_get_meta_data($file);
				$mailbox = @imap_open($metadata['uri'], '', '', OP_READONLY);
				if (!$mailbox) {
					imap_errors();
					$this->markTestSkipped('Requires a local mbox driver');
				}
				imap_close($mailbox);

				$collector = $this->getMockBuilder(EmailCollector::class)->setConstructorArgs(array($db))
					->setMethods(array('getConnectStringIMAP', 'fetchFilters', 'fetchActions', 'update'))->getMock();
				$collector->method('getConnectStringIMAP')->willReturn('');
				$collector->host = 'local';
				$collector->login = 'test';
				$collector->password = '';
				$collector->source_directory = $metadata['uri'];
				$collector->maxemailpercollect = count($messages);
				$collector->filters = array(array('type' => 'unseen', 'status' => 1, 'rulevalue' => ''));
				$collector->actions = array(array('type' => 'recordevent', 'status' => 1, 'actionparam' => ''));
				$result = $collector->doCollectOneCollector();
				fclose($file);
				$this->assertGreaterThanOrEqual(0, $result, $collector->errorsToString());

				$sql = "SELECT id, email_msgid, fk_parent, fk_soc, fk_element, elementtype, extraparams, note FROM ".$db->prefix()."actioncomm";
				$sql .= " WHERE entity = ".((int) $conf->entity)." AND email_msgid LIKE '".$db->escape($tag)."%' ORDER BY id";
				$resql = $db->query($sql);
				$this->assertEquals(count($parents), $db->num_rows($resql));
				foreach ($parents as $number => $parent) {
					$row = $db->fetch_object($resql);
					$this->assertSame($tag.$number.'@example.test', $row->email_msgid);
					$this->assertEquals(0, $row->fk_parent);
					$this->assertEquals($customer->id, $row->fk_soc);
					$this->assertEquals($proposal->id, $row->fk_element);
					$this->assertSame('propal', $row->elementtype);
					$params = json_decode((string) $row->extraparams, true);
					$this->assertEquals($parent ? $ids[$parent] : 0, $params['email_parent_event_id'] ?? 0);
					$this->assertStringContainsString($texts[$number], $row->note);
					if ($parent) {
						$this->assertStringContainsString($texts[$parent], $row->note);
					}
					if ($pass === 0) {
						$ids[$number] = (int) $row->id;
					} else {
						$this->assertEquals($ids[$number], $row->id);
					}
				}
				$db->free($resql);
			}

			$headers = "Message-ID: <".$tag."7@example.test>\nIn-Reply-To: <".$tag."5@example.test>";
			$thread = EmailCollector::getThreadingFromHeader($headers);
			$context = $collector->getCollectedThreadContext($thread, $user, (int) $customer->id, 'propal', (int) $proposal->id);
			$this->assertSame($ids[7], $context['event_id']);
			$this->assertSame($ids[5], $context['parent_event_id']);
			$unrelated = $collector->getCollectedThreadContext($thread, $user, (int) $customer->id, 'propal', $proposal->id + 1);
			$this->assertNull($unrelated['parent_event_id']);
			$this->assertNull($unrelated['event_id']);
			$unrelated = $collector->getCollectedThreadContext($thread, $user, $customer->id + 1, 'propal', (int) $proposal->id);
			$this->assertNull($unrelated['parent_event_id']);
			$this->assertNull($unrelated['event_id']);
			$other = str_replace('5@example.test', '6@example.test', $headers);
			$context = $collector->getCollectedThreadContext(EmailCollector::getThreadingFromHeader($other), $user, (int) $customer->id, 'propal', (int) $proposal->id);
			$this->assertNull($context['parent_event_id']);
		} finally {
			$db->rollback();
			$conf = $oldconf;
		}
	}

	/**
	 * testEmailCollectorDelete
	 *
	 * @param   int $id     Id of order
	 * @return  void
	 *
	 * @depends testEmailCollectorCollect
	 * The depends says test is run only if previous is ok
	 */
	public function testEmailCollectorDelete($id)
	{
		global $conf,$user,$langs,$db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$localobject = new EmailCollector($db);
		$result = $localobject->fetch($id);
		$result = $localobject->delete($user);

		print __METHOD__." id=".$id." result=".$result."\n";
		$this->assertGreaterThan(0, $result);
		return $result;
	}
}
