<?php
/* Copyright (C) 2026 William Mead <william@m34d.com>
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
 *      \file       test/phpunit/RestAPIAgendaEventsGetTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test
 *      \remarks    To run this script as CLI:  phpunit filename.php
 */

require_once __DIR__."/AbstractRestAPITest.php";

/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class RestAPIAgendaEventsGetTest extends AbstractRestAPITest
{
	/**
	 * setUpBeforeClass
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void
	{
		self::assertTrue(isModEnabled('agenda'), 'module agenda must be enabled');
		parent::setUpBeforeClass();
	}

	/**
	 * Call the API and check the error code
	 *
	 * @param string		$endpoint 	Endpoint - "agendaevents/id"
	 * @param string		$test_title	Text to be added to output
	 * @param 'GET'|'POST'|'PUT'|'DELETE'	$method		Call Method
	 * @param mixed			$data		Data that will be JSON encoded (POST/PUT) or sent as query params (GET/DELETE)
	 * @param int			$expected_error	Expected error code
	 *
	 * @return mixed	Decodes JSON value returned by the service
	 */
	private function getUrl($endpoint, $test_title = "", $method = "GET", $data = null, $expected_error = 0)
	{
		$params = '';
		$body = null;
		if ($method === 'POST' || $method === 'PUT') {
			$body = json_encode($data);
		} elseif (!empty($data)) {
			$params = '?'.http_build_query($data);
		}

		$addheaders = array(
			'Content-Type: application/json', 'Accept: application/json', "DOLAPIKEY: {$this->api_key}"
		);

		$url = $this->api_url.'/'.$endpoint.$params;

		$httpmethod = ($method === 'PUT') ? 'PUTALREADYFORMATED' : $method;
		$result = getURLContent($url, $httpmethod, $body, 1, $addheaders, array('http', 'https'), 2);

		$this->assertEquals(0, $result['curl_error_no'], $test_title." Should not have a curl error");

		$object = json_decode($result['content'], true);

		$dbg_info = PHP_EOL.json_encode($result, JSON_PRETTY_PRINT);

		$this->assertNotNull($object, $test_title." - Parsing of JSON result must not be null ".$dbg_info);

		$result['content'] = $object;
		$dbg_info = PHP_EOL.json_encode($result, JSON_PRETTY_PRINT);

		$resultcode = (empty($object['error']['code']) ? 0 : $object['error']['code']);
		$this->assertEquals($expected_error, $resultcode, $test_title." Error code is ".$resultcode." so not ".$expected_error.$dbg_info);

		return $result;
	}

	/**
	 * Create an agenda event owned by the admin user
	 *
	 * @param string	$test	Text to be added to output
	 * @return int				Id of the agenda event
	 */
	private function createEvent($test)
	{
		$data = array(
			"userownerid" => 1,
			"type_code" => "AC_OTH",
			"label" => "Test event ".mt_rand(0, 99999999),
			"datep" => dol_now(),
		);
		$result = $this->getUrl('agendaevents', $test, 'POST', $data);
		$this->assertGreaterThan(0, (int) $result['content'], "$test Id of event is not > 0");

		return (int) $result['content'];
	}

	/**
	 * testRestAgendaEventGet
	 *
	 * @return void
	 */
	public function testRestAgendaEventGet()
	{
		$test = "Get an existing agenda event";

		$event_id = $this->createEvent($test);

		$result = $this->getUrl('agendaevents/'.$event_id, $test, 'GET');
		$this->assertEquals($event_id, (int) ($result['content']['id'] ?? 0), "$test Must return the requested event");
		$this->assertStringStartsWith("Test event ", (string) ($result['content']['label'] ?? ''), "$test Label must be returned");
		$this->assertEquals(1, (int) ($result['content']['userownerid'] ?? 0), "$test Owner must be returned");

		$this->getUrl('agendaevents/'.$event_id, "$test (cleanup)", 'DELETE');
	}

	/**
	 * Native mail triggers, the collector and manual tasks share the same agenda table.
	 *
	 * @return void
	 */
	public function testRecordedEmailsInMixedAgenda()
	{
		$label = 'AgendaMail'.mt_rand();
		$base = array('userownerid' => 1, 'type_code' => 'AC_OTH_AUTO', 'label' => $label, 'datep' => dol_now());
		$envelope = array('email_from' => 'supplier@example.test', 'email_to' => 'buyer@example.test', 'email_subject' => 'Delivery schedule');
		$cases = array(
			array(array('code' => 'AC_EMAIL_IN'), 'incoming'),
			array(array('type_code' => 'AC_EMAIL_IN', 'code' => 'AC_OTH_AUTO'), 'incoming'),
			array(array('code' => 'AC_ORDER_SUPPLIER_SENTBYMAIL'), 'outgoing'),
			array(array('code' => 'AC_PROPAL_SENTBYMAIL'), 'outgoing'),
			array(array('code' => 'AC_EMAIL'), 'outgoing'),
			array(array('type_code' => 'AC_EMAIL', 'percentage' => 100), 'outgoing'),
			array($envelope, 'unknown'),
			array(array('type_code' => 'AC_EMAIL', 'percentage' => 0) + $envelope, null),
			array(array('email_msgid' => 'workflow:decision:19', 'email_subject' => 'Email confirmation'), null),
			array(array('type_code' => 'AC_TEL', 'note_private' => 'Call about the email') + $envelope, null),
			array(array('code' => 'AC_ORDER_SUPPLIER_VALIDATE') + $envelope, null),
		);
		$created = array();
		$expected = array();
		try {
			foreach ($cases as $case) {
				list($fields, $direction) = $case;
				$id = (int) $this->getUrl('agendaevents', $label, 'POST', $fields + $base)['content'];
				$this->assertGreaterThan(0, $id);
				$created[] = $id;
				$event = $this->getUrl('agendaevents/'.$id, $label)['content'];
				$this->assertSame($direction !== null, $event['is_email']);
				$this->assertSame($direction, $event['email_direction']);
				if ($direction !== null) {
					$expected[$direction][] = $id;
				}
			}
			$query = array('sqlfilters' => "(t.label:=:'".$label."')", 'properties' => 'id,is_email,email_direction', 'pagination_data' => 1);
			$mails = $this->getUrl('agendaevents', $label, 'GET', array('email_direction' => 'any', 'limit' => 2, 'page' => 1) + $query)['content'];
			$this->assertSame(7, $mails['pagination']['total']);
			$this->assertSame(array_slice($created, 2, 2), array_map('intval', array_column($mails['data'], 'id')));
			foreach ($expected as $direction => $ids) {
				$rows = $this->getUrl('agendaevents', $label, 'GET', array('email_direction' => $direction) + $query)['content'];
				$this->assertSame($ids, array_map('intval', array_column($rows['data'], 'id')));
				$this->assertSame(array($direction), array_values(array_unique(array_column($rows['data'], 'email_direction'))));
			}
			$count = $this->getUrl('agendaevents', $label, 'GET', array('email_direction' => 'outgoing', 'count' => 1) + $query)['content'];
			$this->assertEquals(4, $count['count']);
			$this->getUrl('agendaevents', $label, 'GET', array('email_direction' => 'invalid') + $query, 400);
		} finally {
			foreach ($created as $id) {
				$this->getUrl('agendaevents/'.$id, $label.' cleanup', 'DELETE');
			}
		}
	}

	/**
	 * The parent keeps the request. Each child stores only its own words.
	 *
	 * @return void
	 */
	public function testEmailReplyUsesExistingAgendaParent()
	{
		$tag = 'reply-'.mt_rand();
		$base = array('userownerid' => 1, 'type_code' => 'AC_OTH_AUTO', 'label' => $tag, 'datep' => dol_now());
		$created = array();
		$save = function ($fields) use ($base, $tag, &$created) {
			$id = (int) $this->getUrl('agendaevents', $tag, 'POST', $fields + $base)['content'];
			$this->assertGreaterThan(0, $id);
			$created[] = $id;
			return $id;
		};
		$rootMid = '<'.$tag.'-out@example.test>';
		$childMid = '<'.$tag.'-in@example.test>';
		$request = 'Please confirm both items';
		try {
			$parent = $save(array('code' => 'AC_EMAIL', 'email_msgid' => $rootMid, 'note_private' => $request));
			$child = $save(array('code' => 'AC_EMAIL_IN', 'email_msgid' => $childMid, 'email_in_reply_to' => $rootMid,
				'note_private' => "Both items are confirmed\n\n> ".$request));
			$event = $this->getUrl('agendaevents/'.$child, $tag)['content'];
			$this->assertSame('incoming', $event['email_direction']);
			$this->assertSame('Both items are confirmed', $event['note_private']);
			$this->assertEquals($parent, $event['fk_parent']);
			$this->assertSame($rootMid, $event['email_in_reply_to']);
			$this->assertSame($rootMid, $event['email_references']);
			$this->assertSame($request, $this->getUrl('agendaevents/'.$parent, $tag)['content']['note_private']);

			$next = $save(array('code' => 'AC_EMAIL', 'email_references' => $rootMid.' '.$childMid,
				'note_private' => "Thank you\n> Both items are confirmed"));
			$event = $this->getUrl('agendaevents/'.$next, $tag)['content'];
			$this->assertEquals($child, $event['fk_parent']);
			$this->assertSame('Thank you', $event['note_private']);
			$this->assertSame($childMid, $event['email_in_reply_to']);
			$this->assertSame($rootMid.' '.$childMid, $event['email_references']);

			// A second outgoing reply branches from the same incoming email.
			$second = $save(array('code' => 'AC_EMAIL', 'email_in_reply_to' => $childMid, 'note_private' => 'When will they ship?'));
			$note = $save(array('type_code' => 'AC_TEL', 'fk_parent' => $child, 'note_private' => 'Call after the email'));
			$received = $this->getUrl('agendaevents/'.$child, $tag)['content'];
			$this->assertSame('Both items are confirmed', $received['note_private']);
			$this->assertSame(array($second, $next), array_column($received['email_replies']['data'], 'id'));
			$this->assertSame(array($child, $child), array_column($received['email_replies']['data'], 'fk_parent'));
			$this->assertSame(array('outgoing', 'outgoing'), array_column($received['email_replies']['data'], 'email_direction'));
			$this->assertSame(array('When will they ship?', 'Thank you'), array_column($received['email_replies']['data'], 'note_private'));
			$this->assertNull($received['email_replies']['next_before_id']);
			$root = $this->getUrl('agendaevents/'.$parent, $tag)['content'];
			$this->assertSame(array($child), array_column($root['email_replies']['data'], 'id'));
			$this->assertArrayNotHasKey('email_replies', $this->getUrl('agendaevents/'.$note, $tag)['content']);
			$this->assertSame(array(), $this->getUrl('agendaevents/'.$second, $tag)['content']['email_replies']['data']);

			// A later reply to the initial request is a sibling, even if References mentions a newer email.
			$sibling = $save(array('code' => 'AC_EMAIL_IN', 'email_in_reply_to' => $rootMid,
				'email_references' => $rootMid.' '.$childMid, 'note_private' => 'An update for the original request'));
			$view = $this->getUrl('agendaevents/'.$second, $tag, 'GET', array('thread_view' => 'conversation'))['content']['email_thread'];
			$this->assertSame($parent, $view['id']);
			$this->assertSame(array($sibling, $child), array_column($view['replies'], 'id'));
			$this->assertSame(array(), $view['replies'][0]['replies']);
			$this->assertSame(array($second, $next), array_column($view['replies'][1]['replies'], 'id'));
			$this->assertSame('When will they ship?', $view['replies'][1]['replies'][0]['note_private']);
			$this->assertArrayNotHasKey('email_thread', $root);
			$this->getUrl('agendaevents/'.$child, $tag, 'GET', array('thread_view' => 'invalid'), 400);

			$ids = array($next, $second);
			for ($i = 0; $i < 9; $i++) {
				$ids[] = $save(array('code' => 'AC_EMAIL', 'email_in_reply_to' => $childMid, 'note_private' => 'Update '.$i));
			}
			$ids = array_reverse($ids);
			$first = $this->getUrl('agendaevents/'.$child, $tag)['content']['email_replies'];
			$this->assertSame(array_slice($ids, 0, 10), array_column($first['data'], 'id'));
			$this->assertSame($ids[9], $first['next_before_id']);
			$last = $this->getUrl('agendaevents/'.$child, $tag, 'GET', array('replies_before' => $first['next_before_id']))['content']['email_replies'];
			$this->assertSame(array_slice($ids, 10), array_column($last['data'], 'id'));
			$this->assertNull($last['next_before_id']);
			$focused = $this->getUrl('agendaevents/'.$next, $tag, 'GET', array('thread_view' => 'conversation'))['content']['email_thread'];
			$branch = $focused['replies'][1];
			$this->assertContains($next, array_column($branch['replies'], 'id'));
			$this->assertSame($first['next_before_id'], $branch['next_before_id']);
			$older = $this->getUrl('agendaevents/'.$child, $tag, 'GET', array('thread_view' => 'branch', 'replies_before' => $branch['next_before_id']))['content']['email_thread'];
			$this->assertSame($child, $older['id']);
			$this->assertSame($parent, $older['fk_parent']);
			$this->assertSame(array($next), array_column($older['replies'], 'id'));


			$generic = $save(array('email_in_reply_to' => $childMid, 'email_from' => 'supplier@example.test', 'email_msgid' => $tag.'-legacy@example.test',
				'note_private' => "We will check\n> ".$request));
			$event = $this->getUrl('agendaevents/'.$generic, $tag)['content'];
			$this->assertEquals($child, $event['fk_parent']);
			$this->assertSame('unknown', $event['email_direction']);
			$this->assertSame('We will check', $event['note_private']);

			$other = $save(array('code' => 'AC_EMAIL_IN', 'email_in_reply_to' => $rootMid,
				'elementtype' => 'project', 'elementid' => 1, 'note_private' => "Yes\n> ".$request));
			$this->assertEquals(0, $this->getUrl('agendaevents/'.$other, $tag)['content']['fk_parent']);

			$save(array('code' => 'AC_EMAIL', 'email_msgid' => $rootMid));
			$orphan = $save(array('code' => 'AC_EMAIL_IN', 'email_in_reply_to' => $rootMid, 'note_private' => '> '.$request));
			$event = $this->getUrl('agendaevents/'.$orphan, $tag)['content'];
			$this->assertEquals(0, $event['fk_parent']);
			$this->assertSame('', (string) $event['note_private']);
			$this->assertEmpty($event['email_in_reply_to']);

			$orphan = $save(array('code' => 'AC_EMAIL_IN', 'email_in_reply_to' => '<missing@example.test>', 'email_references' => $childMid,
				'note_private' => "We will check\n> ".$request));
			$event = $this->getUrl('agendaevents/'.$orphan, $tag)['content'];
			$this->assertEquals(0, $event['fk_parent']);
			$this->assertSame('We will check', $event['note_private']);
		} finally {
			foreach (array_reverse($created) as $id) {
				$this->getUrl('agendaevents/'.$id, $tag.' cleanup', 'DELETE');
			}
		}
	}

	/**
	 * testRestAgendaEventGetNotFound
	 *
	 * @return void
	 */
	public function testRestAgendaEventGetNotFound()
	{
		$test = "Get an agenda event that does not exist";

		$this->getUrl('agendaevents/999999999', $test, 'GET', null, 404);
	}

	/**
	 * testRestAgendaEventGetSpecimen
	 *
	 * The id 0 returns a specimen event
	 *
	 * @return void
	 */
	public function testRestAgendaEventGetSpecimen()
	{
		$test = "Get the specimen agenda event";

		$result = $this->getUrl('agendaevents/0', $test, 'GET');
		$this->assertEquals('Label of event Specimen', $result['content']['label'] ?? null, "$test Must return the specimen");
	}
}
