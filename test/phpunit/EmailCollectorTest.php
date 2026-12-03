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

	/** @return void */
	public function testThreadingUsesOnlyOuterHeadersAndPreservesTheExactParent()
	{
		$headers = "mESSAGE-id:<Now@example.test>\r\nin-reply-to: <Earlier@example.test>\r\nReferences: <Root@example.test>\r\n\t<Latest@example.test>";
		$t = EmailCollector::getThreadingFromHeader($headers."\r\n\r\nIn-Reply-To: <body@example.test>");
		$this->assertSame('Now@example.test', $t['message_id']);
		$this->assertSame('Earlier@example.test', $t['parent_message_id']);
		$this->assertSame(array('Root@example.test', 'Latest@example.test'), $t['references']);
		$this->assertSame('direct_reply', $t['link_type']);
		$this->assertNull(EmailCollector::getThreadingFromHeader("Subject: Forwarded\n\nMessage-ID: <body@example.test>")['message_id']);
		$refs = '<Root@example.test> <Last@example.test>';
		$this->assertSame('Last@example.test', EmailCollector::getMessageThreading('', '', $refs)['parent_message_id']);
		foreach (array(array('<one@example.test> <two@example.test>', $refs), array('invalid', $refs),
			array('', $refs.' broken'), array('<Now@example.test>', $refs)) as $invalid) {
			$t = EmailCollector::getMessageThreading('Now@example.test', $invalid[0], $invalid[1]);
			$this->assertNull($t['parent_message_id']);
			$this->assertSame('unresolved', $t['link_type']);
		}
		$this->assertNull(EmailCollector::getThreadingFromHeader($headers."\r\nIn-Reply-To: <Other@example.test>")['parent_message_id']);
		$this->assertNull(EmailCollector::getThreadingFromHeader($headers."\r\nMessage-ID: <Other@example.test>", 'Now@example.test')['message_id']);
		$this->assertSame('Fallback@example.test', EmailCollector::getThreadingFromHeader('Subject: Notice', 'Fallback@example.test')['message_id']);
	}

	/** @return void */
	public function testCollectorDeliversAgendaIdsForTheExactRecordedMessage()
	{
		global $db, $user, $langs, $conf;
		$db = $this->savdb;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$conf = $this->savconf;
		require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
		$tag = uniqid('collector-');
		$record = static function ($msgid, $parent = '') use ($db, $user) {
			$event = new ActionComm($db);
			$event->type_code = 'AC_OTH_AUTO';
			$event->code = 'AC_EMAIL_IN';
			$event->datep = dol_now();
			$event->label = 'Collected reply';
			$event->userownerid = $user->id;
			$event->email_msgid = $msgid;
			$event->email_in_reply_to = $parent;
			$event->note_private = "Received.\n> Original request";
			return $event->create($user);
		};
		$db->begin();
		try {
			$root = $record($tag.'-root@example.test');
			$mid = $tag.'-answer@example.test';
			$child = $record('<'.$mid.'>', $tag.'-root@example.test');
			$this->assertGreaterThan(0, $root);
			$this->assertGreaterThan(0, $child);
			$t = EmailCollector::getMessageThreading($mid, $tag.'-root@example.test', '');
			$linked = EmailCollector::getRecordedEmailThread($db, $conf->entity, $t, $user);
			$this->assertSame($child, $linked['event_id']);
			$this->assertSame($root, $linked['parent_event_id']);
			$pending = EmailCollector::getMessageThreading($tag.'-pending@example.test', $mid, '');
			$scope = new ActionComm($db);
			$scope->code = 'AC_EMAIL_IN';
			$scope->userownerid = $user->id;
			$scope->email_msgid = $pending['message_id'];
			$scope->email_in_reply_to = $mid;
			$before = EmailCollector::getRecordedEmailThread($db, $conf->entity, $pending, $user, 0, $scope);
			$this->assertNull($before['event_id']);
			$this->assertSame($child, $before['parent_event_id']);
			$scope->userownerid = $user->id + 100;
			$this->assertNull(EmailCollector::getRecordedEmailThread($db, $conf->entity, $pending, $user, 0, $scope)['parent_event_id']);
			$this->assertSame(0, EmailCollector::findRecordedEmailId($db, $conf->entity + 100, $mid));
			$this->assertNull(EmailCollector::getRecordedEmailThread($db, $conf->entity, $t, $user, $root)['event_id']);
			$this->assertGreaterThan(0, $record($mid));
			$this->assertSame(-2, EmailCollector::findRecordedEmailId($db, $conf->entity, $mid));
			$this->assertNull(EmailCollector::getRecordedEmailThread($db, $conf->entity, $t, $user)['event_id']);
		} finally {
			$db->rollback();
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
