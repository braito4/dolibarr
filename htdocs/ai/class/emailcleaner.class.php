<?php
/* Copyright (C) 2026  Braito                  <braito4@hotmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    htdocs/ai/class/emailcleaner.class.php
 * \ingroup ai
 * \brief   Service class to clean EmailCollector messages without business decisions.
 */

require_once DOL_DOCUMENT_ROOT.'/emailcollector/class/emailcollector.class.php';

/**
 * Class EmailCleaner
 */
class EmailCleaner
{
	private const TABLE_AI_REQUEST_LOG = 'ai_request_log';

	/**
	 * @var DoliDB
	 */
	public $db;

	/**
	 * Constructor.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Check if the runtime dependencies for EmailCleaner are available.
	 *
	 * @return bool
	 */
	public static function isRuntimeAvailable()
	{
		if (!isModEnabled('ai')) return false;
		if (!isModEnabled('emailcollector')) return false;
		return true;
	}

	/**
	 * Check if the EmailCollector hook action targets EmailCleaner.
	 *
	 * @param string $action Hook action
	 * @return bool
	 */
	public static function isEmailCollectorHookAction($action)
	{
		$actionCode = dol_strtolower(trim((string) $action));
		if (strpos($actionCode, 'hook') !== 0) return false;
		return in_array($actionCode, array('hook_ai_emailcleaner', 'hookaiemailcleaner'), true);
	}

	/**
	 * Process one EmailCollector message through the isolated EmailCleaner workflow.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object EmailCollector object
	 * @return array<string,mixed>
	 */
	public function processEmailCollectorMessage($parameters, &$object)
	{
		global $conf, $dolibarr_main_data_root, $user;


		$bodyWithQuoteMarkers = (string) ($parameters['messagehtml'] ?? '');
		$plainBody = (string) ($parameters['messagetext'] ?? '');
		$rawBody = self::normalizeText($plainBody !== '' ? $plainBody : $bodyWithQuoteMarkers);
		$subject = (string) ($parameters['subject'] ?? '');
		$header = (string) ($parameters['header'] ?? '');
		// Email sender metadata; the SQL plugin treats variables named 'from' as SQL clauses.
		// @phan-suppress-next-line SqlInjection
		$from = (string) ($parameters['from'] ?? '');
		$to = EmailCollector::extractHeaderFieldValue($header, 'To');
		$cc = EmailCollector::extractHeaderFieldValue($header, 'Cc');
		$replyTo = EmailCollector::extractHeaderFieldValue($header, 'Reply-To');
		$headerDate = EmailCollector::extractHeaderFieldValue($header, 'Date');
		$collectorId = (!empty($object->id) ? (int) $object->id : 0);
		$entity = (!empty($conf->entity) ? (int) $conf->entity : 1);
		$threading = $parameters['email_threading'] ?? null;
		if ($threading === null) {
			// Older callers only provide raw headers. Use the same collector and access checks.
			$threading = EmailCollector::getThreadingFromHeader($header);
			if ($user instanceof User && $user->id > 0) {
				$threading = EmailCollector::getRecordedEmailThread($this->db, $entity, $threading, $user);
			}
		}
		$inReplyTo = (string) $threading['in_reply_to'];
		$references = $threading['references'];
		$isolatedMode = (int) getDolGlobalInt('AI_EMAILCLEANER_ISOLATED_MODE', 1);
		$thirdpartyId = ($isolatedMode ? 0 : (!empty($parameters['thirdpartyid']) ? (int) $parameters['thirdpartyid'] : 0));
		$objectId = ($isolatedMode ? 0 : (!empty($parameters['objectid']) ? (int) $parameters['objectid'] : 0));
		$hasAttachments = (!empty($parameters['attachments']) && is_array($parameters['attachments']));
		$actionParamRaw = (string) ($parameters['actionparam'] ?? '');
		$actionParamCfg = self::parseActionParamConfig($actionParamRaw);
		$contextProfileCode = trim((string) (!empty($actionParamCfg['context_profile_code']) ? $actionParamCfg['context_profile_code'] : ''));
		$contextProfileVersion = trim((string) (!empty($actionParamCfg['context_profile_version']) ? $actionParamCfg['context_profile_version'] : ''));

		if ($rawBody === '' && !$hasAttachments && empty($parameters['savedattachments'])) return array();

		$msgid = (string) $threading['message_id'];
		if ($msgid === '') {
			$msgid = sha1($subject."\n".$from."\n".dol_substr($rawBody, 0, 4000, '8bit'));
		}
		$messageScopes = EmailCollector::buildMessageScopesBasic($bodyWithQuoteMarkers !== '' ? $bodyWithQuoteMarkers : $rawBody, $subject, $from, $headerDate, $msgid, $inReplyTo, $references);
		$replyOnly = (string) ($messageScopes['reply_only'] ?? '');
		$quotedContext = (string) ($messageScopes['quoted_context'] ?? '');
		$actioncommId = (int) ($threading['event_id'] ?? 0);
		$emailContext = array(
			'threading' => $threading,
			'addresses' => array(
				'from' => $from,
				'to' => ($to !== '' ? $to : null),
				'cc' => ($cc !== '' ? $cc : null),
				'reply_to' => ($replyTo !== '' ? $replyTo : null),
			),
			'meta' => array(
				'date_header' => ($headerDate !== '' ? $headerDate : null),
				'subject' => $subject,
				'subject_normalized' => self::normalizeText($subject),
				'collector_id' => $collectorId,
				'thirdparty_id' => ($thirdpartyId > 0 ? $thirdpartyId : null),
				'object_id' => ($objectId > 0 ? $objectId : null),
				'has_attachments' => ($hasAttachments ? 1 : 0),
				'isolated_mode' => ($isolatedMode ? 1 : 0),
			),
			'body_context' => array(
				'reply_only' => ($replyOnly !== '' ? $replyOnly : null),
				'quoted_context' => ($quotedContext !== '' ? $quotedContext : null),
				'has_quoted_context' => ($quotedContext !== '' ? 1 : 0),
				'quoted_block_count' => count((array) ($messageScopes['quoted_blocks'] ?? array())),
				'quoted_blocks' => (array) ($messageScopes['quoted_blocks'] ?? array()),
				'parsing_warnings' => (array) ($messageScopes['parsing_warnings'] ?? array()),
			),
			'timeline' => array(
				'order' => 'current_then_quoted_newest_to_oldest',
				'entries' => (array) ($messageScopes['timeline'] ?? array()),
			),
		);
		$attachmentRows = self::collectAttachmentRows(
			(isset($parameters['attachments']) && is_array($parameters['attachments']) ? $parameters['attachments'] : array()),
			(isset($parameters['savedattachments']) && is_array($parameters['savedattachments']) ? $parameters['savedattachments'] : array()),
			(string) ($parameters['savedattachmentsdir'] ?? '')
		);
		$hasPdfAttachments = false;
		foreach ($attachmentRows as $attRow) {
			if (!empty($attRow['is_pdf'])) {
				$hasPdfAttachments = true;
				break;
			}
		}

		$sender = empty($parameters['fromtext']) ? $from : $parameters['fromtext'].' <'.$from.'>';
		$cleanResult = $replyOnly !== '' ? $this->runEmailCleaner($subject, $sender, $replyOnly) : array();
		$cleanedText = (string) ($cleanResult['clean_body'] ?? '');
		$confidence = (float) ($cleanResult['confidence'] ?? 0.0);
		$segments = (!empty($cleanResult['segments']) && is_array($cleanResult['segments'])) ? $cleanResult['segments'] : array();
		$emailUnderstanding = (!empty($cleanResult['email_understanding']) && is_array($cleanResult['email_understanding'])) ? $cleanResult['email_understanding'] : self::buildFallbackEmailUnderstanding($cleanedText);
		$engine = (string) ($cleanResult['engine'] ?? 'fallback');
		$fallbackUsed = !empty($cleanResult['fallback_used']);
		$hCleanup = self::buildNoiseSummaryFromSegments($segments);
		$emailContext['body_context']['excluded_context_summary'] = $hCleanup;
		$complianceMeta = self::buildComplianceMetadata($engine, $fallbackUsed, $confidence);
		$pdfAttachmentItems = array();
		if ($hasPdfAttachments) {
			foreach ($attachmentRows as $attRow) {
				if (empty($attRow['is_pdf'])) continue;
				$pdfAttachmentItems[] = array(
					'name' => (string) ($attRow['name'] ?? ''),
					'relative_path' => (string) ($attRow['relative_path'] ?? ''),
					'sha256' => (string) ($attRow['sha256'] ?? ''),
					'detected_doc_type' => self::detectPdfDocTypeFromAttachmentName((string) ($attRow['name'] ?? '')),
					'linking_target' => 'actioncomm',
					'final_object_attachment_pending' => 1,
				);
			}
		}
		// The review receives only the useful words. Detailed source and quoted text stay in the cleaning record.
		$reviewContext = $emailContext;
		unset($reviewContext['body_context']['reply_only'], $reviewContext['body_context']['quoted_context'], $reviewContext['body_context']['quoted_blocks'], $reviewContext['timeline']);
		$handoffPayload = array(
			'handoff_version' => 'emailcleaner_v2',
			'email' => array(
				'subject' => $subject,
				'from' => $from,
				'date' => ($headerDate !== '' ? $headerDate : null),
				'raw_hash' => hash('sha256', $rawBody),
				'message_id' => $msgid,
			),
			'relevant_text' => array(
				array(
					'type' => 'main_content',
					'text' => $cleanedText,
					'confidence' => $confidence,
					'source' => 'clean_body',
				),
			),
			'email_understanding' => $emailUnderstanding,
			'conversation_context' => $reviewContext,
			'supporting_evidence' => array(
				'segment_count' => count($segments),
				'fallback_used' => ($fallbackUsed ? 1 : 0),
				'understanding_source' => ($engine === 'ai' ? 'ai_structured_preprocess' : 'fallback_clean_text'),
			),
			'excluded_noise_summary' => $hCleanup,
			'compliance' => $complianceMeta,
			'needs_reprocessing' => ($fallbackUsed || $confidence < (float) getDolGlobalString('AI_EMAILCLEANER_MIN_CONFIDENCE', '0.60') ? 1 : 0),
			'needs_pdf_linking' => ($hasPdfAttachments ? 1 : 0),
			'pdf_attachments' => $pdfAttachmentItems,
		);

		$baseDir = (!empty($conf->ai->dir_output) ? $conf->ai->dir_output : $dolibarr_main_data_root.'/ai');
		$storeDir = rtrim($baseDir, '/').'/emailcleaner/entity_'.$entity;
		dol_mkdir($storeDir);

		$safeKey = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $msgid);
		if ($safeKey === '' || $safeKey === null) $safeKey = sha1($msgid);
		if (dol_strlen($safeKey) > 180) $safeKey = dol_substr($safeKey, 0, 180);

		$payload = array(
			'entity' => $entity,
			'collector_id' => $collectorId,
			'isolated_mode' => ($isolatedMode ? 1 : 0),
			'message_id' => $msgid,
			'email_from' => $from,
			'email_subject' => $subject,
			'raw_hash' => hash('sha256', $rawBody),
			'clean_hash' => hash('sha256', $cleanedText),
			'raw_body' => $rawBody,
			'clean_body' => $cleanedText,
			'segments' => $segments,
			'cleaning_confidence' => $confidence,
			'cleaning_model' => ($engine === 'ai' ? 'auto' : null),
			'prompt_code' => 'email_cleaner_v2',
			'prompt_version' => '3',
			'context_profile_code' => ($contextProfileCode !== '' ? $contextProfileCode : null),
			'context_profile_version' => ($contextProfileVersion !== '' ? $contextProfileVersion : null),
			'engine' => $engine,
			'fallback_used' => ($fallbackUsed ? 1 : 0),
			'email_context' => $emailContext,
			'email_understanding' => $emailUnderstanding,
			'compliance' => $complianceMeta,
			'handoff_payload_json' => $handoffPayload,
			'date_cleaning_gmt' => dol_print_date(dol_now('gmt'), '%Y-%m-%d %H:%M:%S'),
		);

		$payload['fk_actioncomm'] = ($actioncommId > 0 ? $actioncommId : null);

		$aiRequestLogId = $this->insertAiRequestLogRow(
			$entity,
			$actioncommId,
			$collectorId,
			$msgid,
			$rawBody,
			$cleanedText,
			$segments,
			$confidence,
			$engine,
			($engine === 'ai' ? 'auto' : null),
			'email_cleaner_v2',
			'3',
			$contextProfileCode,
			$contextProfileVersion,
			$emailContext,
			$emailUnderstanding,
			$handoffPayload,
			$payload
		);
		if ($aiRequestLogId > 0) {
			$payload['ai_request_log_id'] = $aiRequestLogId;
			$handoffPayload['ai_request_log_id'] = $aiRequestLogId;
			$payload['handoff_payload_json'] = $handoffPayload;
		} elseif ($actioncommId <= 0) {
			$payload['ai_request_log_status'] = 'not_persisted_no_event';
		} elseif (!getDolGlobalInt('AI_LOG_REQUESTS')) {
			$payload['ai_request_log_status'] = 'not_persisted_logging_disabled';
		} else {
			$payload['ai_request_log_status'] = 'not_persisted_storage_unavailable';
		}

		$json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($json !== false) {
			$file = $storeDir.'/'.dol_sanitizeFileName($safeKey).'.json';
			dol_syslog(__METHOD__.": save email cleaner output into ".$file, LOG_DEBUG);
			@file_put_contents($file, $json);
			$payload['file'] = $file;
		}

		return $payload;
	}

	/**
	 * Insert cleaner output in the shared AI request log.
	 *
	 * @param int $entity Entity id
	 * @param int $actioncommId Agenda event id
	 * @param int $collectorId Collector id
	 * @param string $msgid Message id
	 * @param string $rawBody Raw message body
	 * @param string $cleanedText Cleaned message body
	 * @param array<int,array<string,mixed>> $segments Cleaner segments
	 * @param float $confidence Cleaner confidence
	 * @param string $engine Cleaner engine
	 * @param string|null $model AI model identifier
	 * @param string $promptCode Prompt code
	 * @param string $promptVersion Prompt version
	 * @param string $contextProfileCode Context profile code
	 * @param string $contextProfileVersion Context profile version
	 * @param array<string,mixed> $emailContext Extracted email context
	 * @param array<string,mixed> $emailUnderstanding Structured email understanding
	 * @param array<string,mixed> $handoffPayload Handoff payload
	 * @param array<string,mixed> $payload Full cleaner payload
	 * @return int
	 */
	private function insertAiRequestLogRow($entity, $actioncommId, $collectorId, $msgid, $rawBody, $cleanedText, $segments, $confidence, $engine, $model, $promptCode, $promptVersion, $contextProfileCode, $contextProfileVersion, $emailContext, $emailUnderstanding, $handoffPayload, $payload)
	{
		global $user;

		if ($actioncommId <= 0) return 0;
		if (!getDolGlobalInt('AI_LOG_REQUESTS')) return 0;
		if (!$this->isAiRequestLogTableAvailable()) return 0;

		require_once DOL_DOCUMENT_ROOT.'/ai/lib/ai.lib.php';

		$inputMetadata = array(
			'source' => 'emailcollector',
			'collector_id' => (int) $collectorId,
			'message_id' => (string) $msgid,
			'raw_hash' => hash('sha256', (string) $rawBody),
			'clean_hash' => hash('sha256', (string) $cleanedText),
			'prompt_code' => (string) $promptCode,
			'prompt_version' => (string) $promptVersion,
			'context_profile_code' => ($contextProfileCode !== '' ? (string) $contextProfileCode : null),
			'context_profile_version' => ($contextProfileVersion !== '' ? (string) $contextProfileVersion : null),
		);
		$outputJson = array(
			'clean_body' => $cleanedText,
			'segments' => (is_array($segments) ? $segments : array()),
			'cleaning_confidence' => (float) $confidence,
			'cleaning_model' => ($model !== null && $model !== '' ? (string) $model : null),
			'engine' => (string) $engine,
			'collector_id' => (int) $collectorId,
			'message_id' => (string) $msgid,
			'context_profile_code' => ($contextProfileCode !== '' ? (string) $contextProfileCode : null),
			'context_profile_version' => ($contextProfileVersion !== '' ? (string) $contextProfileVersion : null),
			'email_context' => (is_array($emailContext) ? $emailContext : array()),
			'email_understanding' => (is_array($emailUnderstanding) ? $emailUnderstanding : array()),
			'handoff_payload_json' => (is_array($handoffPayload) ? $handoffPayload : array()),
			'cleaner_payload' => (is_array($payload) ? $payload : array()),
		);
		$inputMetadataRaw = json_encode($inputMetadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$outputRaw = json_encode($outputJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($inputMetadataRaw === false || $outputRaw === false) return 0;

		$inputHash = hash('sha256', (string) $msgid);
		$outputHash = hash('sha256', $outputRaw);
		$securityHash = hash('sha256', ((int) $entity).'|'.((int) $actioncommId).'|email_cleaner|'.$inputHash.'|'.$outputHash);
		$minConfidence = (float) getDolGlobalString('AI_EMAILCLEANER_MIN_CONFIDENCE', '0.60');
		if ($minConfidence <= 0 || $minConfidence > 1) $minConfidence = 0.60;
		$status = ((float) $confidence >= $minConfidence ? 'Success' : 'LowConfidence');
		if ((string) $engine === 'fallback') $status = 'Fallback';
		$provider = ((string) $engine === 'ai' ? 'dolibarr_ai' : 'fallback');
		// Plain log text, escaped by ai_log_request() when building the INSERT.
		// @phan-suppress-next-line SqlInjection
		$queryText = 'EmailCleaner message '.$msgid;

		// Use the shared logger so the module logging policy also applies to collected emails.
		$context = array(
			'fk_actioncomm' => (int) $actioncommId,
			'input_hash' => $inputHash,
			'output_hash' => $outputHash,
			'security_hash' => $securityHash,
			'preserve_payloads' => true,
		);
		$logId = 0;
		ai_log_request(
			$this->db,
			$user,
			$queryText,
			array('tool' => 'email_cleaner'),
			$provider,
			0.0,
			(float) $confidence,
			$status,
			'',
			$inputMetadataRaw,
			$outputRaw,
			$context,
			$logId
		);

		return $logId;
	}

	/**
	 * Check if the shared AI request log table is available.
	 *
	 * @return bool
	 */
	private function isAiRequestLogTableAvailable()
	{
		static $available = null;
		if ($available !== null) return $available;
		$available = (bool) count($this->db->DDLInfoTable(MAIN_DB_PREFIX.self::TABLE_AI_REQUEST_LOG));
		return $available;
	}

	/**
	 * Parse action parameter configuration (JSON).
	 *
	 * @param string $raw Raw action parameter
	 * @return array<string,mixed>
	 */
	public static function parseActionParamConfig($raw)
	{
		$raw = trim((string) $raw);
		if ($raw === '') return array();
		if ($raw[0] !== '{') return array('context_profile_code' => $raw);
		$dec = json_decode($raw, true);
		if (!is_array($dec)) return array();
		return $dec;
	}

	/**
	 * Build minimal excluded-noise summary from segments.
	 *
	 * @param array<int,mixed> $segments Segments returned by the cleaner
	 * @return array<string,mixed>
	 */
	public static function buildNoiseSummaryFromSegments($segments)
	{
		$out = array('counts' => array(), 'samples' => array());
		if (empty($segments) || !is_array($segments)) return $out;
		foreach ($segments as $seg) {
			if (!is_array($seg)) continue;
			$type = dol_strtolower(trim((string) ($seg['type'] ?? 'unknown')));
			$text = trim((string) ($seg['text'] ?? ''));
			if ($type === '') $type = 'unknown';
			if (empty($out['counts'][$type])) $out['counts'][$type] = 0;
			$out['counts'][$type]++;
			if ($text !== '' && (empty($out['samples'][$type]) || !is_array($out['samples'][$type]))) $out['samples'][$type] = array();
			if ($text !== '' && count($out['samples'][$type]) < 2) {
				$out['samples'][$type][] = (dol_strlen($text) > 180 ? dol_substr($text, 0, 180) : $text);
			}
		}
		return $out;
	}

	/**
	 * Build compliance metadata for transparency and supervision.
	 *
	 * @param string $engine Cleaner engine
	 * @param bool $fallbackUsed 1 if fallback mode was used
	 * @param float $confidence Cleaner confidence
	 * @return array<string,mixed>
	 */
	public static function buildComplianceMetadata($engine, $fallbackUsed, $confidence)
	{
		$minConfidence = (float) getDolGlobalString('AI_EMAILCLEANER_MIN_CONFIDENCE', '0.60');
		if ($minConfidence <= 0 || $minConfidence > 1) $minConfidence = 0.60;

		return array(
			'ai_transparency_label' => 'AI-generated technical preprocessing output',
			'human_review_required' => 1,
			'autonomous_business_action_allowed' => 0,
			'pii_redaction_enabled' => (getDolGlobalInt('AI_PRIVACY_REDACTION', 0) ? 1 : 0),
			'ai_system_used' => ((string) $engine === 'ai' ? 1 : 0),
			'fallback_used' => ($fallbackUsed ? 1 : 0),
			'cleaning_confidence' => (float) $confidence,
			'confidence_threshold' => $minConfidence,
			'policy_scope' => 'diagnostic_only_no_business_decision',
		);
	}

	/**
	 * Extract attachment rows with stable metadata.
	 *
	 * @param array<int,mixed> $attachments EmailCollector attachments
	 * @param array<int,mixed> $savedAttachments Saved attachment metadata
	 * @param string $savedDir Directory where attachments were saved
	 * @return array<int,array<string,mixed>>
	 */
	public static function collectAttachmentRows($attachments, $savedAttachments, $savedDir = '')
	{
		$out = array();
		$savedByName = array();
		if (is_array($savedAttachments)) {
			foreach ($savedAttachments as $sa) {
				if (!is_array($sa)) continue;
				$n = trim((string) ($sa['name'] ?? ''));
				if ($n === '') continue;
				$savedByName[dol_strtolower($n)] = $sa;
			}
		}

		if (is_array($attachments)) {
			foreach ($attachments as $att) {
				$name = '';
				$relative = '';
				$sha = '';
				if (is_object($att)) {
					if (is_callable(array($att, 'getName'))) $name = (string) call_user_func(array($att, 'getName'));
					if (is_callable(array($att, 'getPath'))) $relative = (string) call_user_func(array($att, 'getPath'));
					if (is_callable(array($att, 'getContent'))) {
						$content = (string) call_user_func(array($att, 'getContent'));
						if ($content !== '') $sha = hash('sha256', $content);
					}
				} elseif (is_array($att)) {
					$name = (string) (!empty($att['name']) ? $att['name'] : '');
					$relative = (string) (!empty($att['path']) ? $att['path'] : '');
				}
				if ($name === '') continue;
				$lookup = dol_strtolower($name);
				if (isset($savedByName[$lookup]) && is_array($savedByName[$lookup])) {
					$sa = $savedByName[$lookup];
					if (!empty($sa['relative_path'])) $relative = (string) $sa['relative_path'];
					if (!empty($sa['sha256'])) $sha = (string) $sa['sha256'];
				}
				if ($sha === '' && $relative !== '') {
					$candidate = $relative;
					if ($candidate[0] !== '/' && $savedDir !== '') $candidate = rtrim($savedDir, '/').'/'.$candidate;
					if (@is_readable($candidate)) {
						$h = @hash_file('sha256', $candidate);
						if (is_string($h)) $sha = $h;
					}
				}
				$ext = dol_strtolower(pathinfo($name, PATHINFO_EXTENSION));
				$out[] = array(
					'name' => $name,
					'relative_path' => $relative,
					'sha256' => $sha,
					'is_pdf' => ($ext === 'pdf'),
				);
			}
		}

		if (empty($out) && is_array($savedAttachments)) {
			foreach ($savedAttachments as $sa) {
				if (!is_array($sa)) continue;
				$name = trim((string) ($sa['name'] ?? ''));
				if ($name === '') continue;
				$ext = dol_strtolower(pathinfo($name, PATHINFO_EXTENSION));
				$out[] = array(
					'name' => $name,
					'relative_path' => (string) ($sa['relative_path'] ?? ''),
					'sha256' => (string) ($sa['sha256'] ?? ''),
					'is_pdf' => ($ext === 'pdf'),
				);
			}
		}

		return $out;
	}

	/**
	 * Detect a generic document-like type from attachment metadata.
	 *
	 * @param string $filename Attachment filename
	 * @return string
	 */
	public static function detectPdfDocTypeFromAttachmentName($filename)
	{
		$ext = dol_strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
		return ($ext === 'pdf' ? 'pdf_document' : 'unknown');
	}

	/**
	 * Run AI cleaner with conservative fallback.
	 *
	 * @param string $subject Email subject
	 * @param string $from Sender address
	 * @param string $rawBody Raw email body
	 * @return array<string,mixed>
	 */
	public function runEmailCleaner($subject, $from, $rawBody)
	{
		$fallbackCleanBody = self::cleanRelevantText($rawBody, array(), $from);
		$out = array(
			'clean_body' => $fallbackCleanBody,
			'confidence' => 0.40,
			'segments' => array(),
			'email_understanding' => self::buildFallbackEmailUnderstanding($fallbackCleanBody),
			'engine' => 'fallback',
			'fallback_used' => true,
		);

		require_once DOL_DOCUMENT_ROOT.'/ai/class/ai.class.php';
		$ai = new Ai($this->db);
		if (empty($ai->getApiService()) || $ai->getApiService() === '-1') return $out;

		$maxInput = (int) getDolGlobalInt('AI_EMAILCLEANER_MAX_INPUT', 16000);
		if ($maxInput <= 1000) $maxInput = 16000;
		$redactionEnabled = (int) getDolGlobalInt('AI_PRIVACY_REDACTION', 0);
		$guard = null;
		$fromForPrompt = $from;
		$subjectForPrompt = $subject;
		$bodyForPrompt = $rawBody;
		if (dol_strlen($bodyForPrompt) > $maxInput) {
			$bodyForPrompt = dol_substr($bodyForPrompt, 0, $maxInput);
		}
		if ($redactionEnabled) {
			require_once DOL_DOCUMENT_ROOT.'/ai/class/privacy_guard.class.php';
			if (class_exists('PrivacyGuard')) {
				$guard = new PrivacyGuard();
				$fromForPrompt = $guard->mask((string) $fromForPrompt);
				$subjectForPrompt = $guard->mask((string) $subjectForPrompt);
				$bodyForPrompt = $guard->mask((string) $bodyForPrompt);
			}
		}

		$prompt = "You are an EmailCleaner and structured email preprocessor for ERP ingestion.\n";
		$prompt .= "Task: separate current message content from quoted thread/noise and extract neutral understanding of the email.\n";
		$prompt .= "Important constraints:\n";
		$prompt .= "- Do NOT classify business intent and do NOT decide any action.\n";
		$prompt .= "- Do NOT create, update, approve, reject, match, or route business objects.\n";
		$prompt .= "- Extract only explicit information present in the email. Do not guess missing dates, amounts, references, contacts, or meaning.\n";
		$prompt .= "- Retain the exact words of all facts, dates, quantities, terms, exceptions, negative answers, corrections and questions. Keep uncertain lines.\n";
		$prompt .= "- Segment the supplied text in order using complete, verbatim lines. Mark only greetings, signatures, boilerplate and quoted history as noise. A substantive sentence in a footer stays main_content.\n";
		$prompt .= "- Return valid JSON only.\n";
		$prompt .= "JSON schema:\n";
		$prompt .= "{\n";
		$prompt .= "  \"clean_body\": string,\n";
		$prompt .= "  \"segments\": [\n";
		$prompt .= "    {\"type\":\"main_content|quoted_thread|greeting|signature|legal_disclaimer|environmental_notice|security_notice|social_footer|system_noise|unknown\",\"text\":string}\n";
		$prompt .= "  ],\n";
		$prompt .= "  \"email_understanding\": {\n";
		$prompt .= "    \"key_points\": string[],\n";
		$prompt .= "    \"standardized\": {\n";
		$prompt .= "      \"dates\": string[],\n";
		$prompt .= "      \"amounts\": string[],\n";
		$prompt .= "      \"references\": string[],\n";
		$prompt .= "      \"contacts\": string[],\n";
		$prompt .= "      \"languages\": string[]\n";
		$prompt .= "    },\n";
		$prompt .= "    \"categories\": {\n";
		$prompt .= "      \"topics\": string[],\n";
		$prompt .= "      \"referenced_items\": string[],\n";
		$prompt .= "      \"requested_operations\": string[],\n";
		$prompt .= "      \"risks_or_warnings\": string[],\n";
		$prompt .= "      \"noise_types\": string[]\n";
		$prompt .= "    },\n";
		$prompt .= "    \"structured\": {\n";
		$prompt .= "      \"primary_elements\": string[],\n";
		$prompt .= "      \"secondary_elements\": string[],\n";
		$prompt .= "      \"other_elements\": string[]\n";
		$prompt .= "    }\n";
		$prompt .= "  },\n";
		$prompt .= "  \"confidence\": number\n";
		$prompt .= "}\n";
		$prompt .= "Constraints:\n";
		$prompt .= "- clean_body contains the relevant original lines with their original wording and order.\n";
		$prompt .= "- key_points max 8 items, each max 160 chars.\n";
		$prompt .= "- every standardized/categories/structured list max 10 items, each max 180 chars.\n";
		$prompt .= "Email metadata:\n";
		$prompt .= "FROM: ".$fromForPrompt."\n";
		$prompt .= "SUBJECT: ".$subjectForPrompt."\n";
		$prompt .= "BODY:\n".$bodyForPrompt;

		$generated = $ai->generateContent($prompt, 'auto', 'textgeneration', '');
		if (is_array($generated) && !empty($generated['error'])) return $out;
		if (!is_string($generated) || trim($generated) === '') return $out;
		if ($guard) {
			$generated = $guard->unmaskAiResponse($generated);
		}

		$decoded = self::decodeJsonFromAiString($generated);
		if (empty($decoded) || !is_array($decoded)) return $out;



		$confidence = (float) ($decoded['confidence'] ?? 0.0);
		if ($confidence < 0) $confidence = 0;
		if ($confidence > 1) $confidence = 1;

		$minConfidence = (float) getDolGlobalString('AI_EMAILCLEANER_MIN_CONFIDENCE', '0.60');
		if ($minConfidence <= 0 || $minConfidence > 1) $minConfidence = 0.60;

		$segments = array();
		if (!empty($decoded['segments']) && is_array($decoded['segments'])) {
			foreach ($decoded['segments'] as $seg) {
				if (!is_array($seg)) continue;
				$type = trim((string) ($seg['type'] ?? 'unknown'));
				$text = self::normalizeText((string) ($seg['text'] ?? ''));
				if ($text === '') continue;
				if ($type === '') $type = 'unknown';
				$segments[] = array('type' => $type, 'text' => $text);
				if (count($segments) >= 80) break;
			}
		}

		if (!$segments) return $out;

		if ($confidence < $minConfidence) {
			// Conservative fallback: keep more context if confidence is low.
			$out['clean_body'] = self::cleanRelevantText($rawBody, array(), $from);
			$out['confidence'] = $confidence;
			$out['segments'] = $segments;
			$out['email_understanding'] = self::sanitizeEmailUnderstanding($decoded['email_understanding'] ?? array(), $out['clean_body']);
			$out['engine'] = 'ai_low_confidence_fallback';
			$out['fallback_used'] = true;
			return $out;
		}

		$cleanBody = self::cleanRelevantText($rawBody, $segments, $from);
		$out['clean_body'] = $cleanBody;
		$out['confidence'] = $confidence;
		$out['segments'] = $segments;
		$out['email_understanding'] = self::sanitizeEmailUnderstanding($decoded['email_understanding'] ?? array(), $cleanBody);
		$out['engine'] = 'ai';
		$out['fallback_used'] = false;

		return $out;
	}

	/**
	 * Build a minimal understanding payload when AI structured preprocessing is unavailable.
	 *
	 * @param string $cleanBody Cleaned body
	 * @return array<string,mixed>
	 */
	private static function buildFallbackEmailUnderstanding($cleanBody)
	{
		$cleanBody = self::normalizeText((string) $cleanBody);
		$keyPoints = array();
		if ($cleanBody !== '') {
			$lines = preg_split("/\n/", $cleanBody);
			if (is_array($lines)) {
				foreach ($lines as $line) {
					$line = trim((string) $line);
					if ($line === '') continue;
					$line = preg_replace('/\s+/', ' ', $line);
					if (dol_strlen($line) > 160) $line = dol_substr($line, 0, 160);
					$keyPoints[] = $line;
					if (count($keyPoints) >= 5) break;
				}
			}
		}

		return array(
			'key_points' => $keyPoints,
			'standardized' => array(
				'dates' => array(),
				'amounts' => array(),
				'references' => array(),
				'contacts' => array(),
				'languages' => array(),
			),
			'categories' => array(
				'topics' => array(),
				'referenced_items' => array(),
				'requested_operations' => array(),
				'risks_or_warnings' => array(),
				'noise_types' => array(),
			),
			'structured' => array(
				'primary_elements' => $keyPoints,
				'secondary_elements' => array(),
				'other_elements' => array(),
			),
		);
	}

	/**
	 * Sanitize structured understanding returned by AI.
	 *
	 * @param mixed $raw Raw AI understanding payload
	 * @param string $fallbackCleanBody Cleaned body used as fallback
	 * @return array<string,mixed>
	 */
	private static function sanitizeEmailUnderstanding($raw, $fallbackCleanBody = '')
	{
		if (!is_array($raw)) {
			return self::buildFallbackEmailUnderstanding($fallbackCleanBody);
		}

		$out = self::buildFallbackEmailUnderstanding('');
		$out['key_points'] = self::sanitizeStringList($raw['key_points'] ?? array(), 8, 160);

		$standardized = (isset($raw['standardized']) && is_array($raw['standardized'])) ? $raw['standardized'] : array();
		$out['standardized'] = array(
			'dates' => self::sanitizeStringList($standardized['dates'] ?? array(), 10, 80),
			'amounts' => self::sanitizeStringList($standardized['amounts'] ?? array(), 10, 80),
			'references' => self::sanitizeStringList($standardized['references'] ?? array(), 10, 120),
			'contacts' => self::sanitizeStringList($standardized['contacts'] ?? array(), 10, 160),
			'languages' => self::sanitizeStringList($standardized['languages'] ?? array(), 5, 40),
		);

		$categories = (isset($raw['categories']) && is_array($raw['categories'])) ? $raw['categories'] : array();
		$out['categories'] = array(
			'topics' => self::sanitizeStringList($categories['topics'] ?? array(), 10, 160),
			'referenced_items' => self::sanitizeStringList($categories['referenced_items'] ?? array(), 10, 160),
			'requested_operations' => self::sanitizeStringList($categories['requested_operations'] ?? array(), 10, 160),
			'risks_or_warnings' => self::sanitizeStringList($categories['risks_or_warnings'] ?? array(), 10, 180),
			'noise_types' => self::sanitizeStringList($categories['noise_types'] ?? array(), 10, 80),
		);

		$structured = (isset($raw['structured']) && is_array($raw['structured'])) ? $raw['structured'] : array();
		$out['structured'] = array(
			'primary_elements' => self::sanitizeStringList($structured['primary_elements'] ?? array(), 12, 180),
			'secondary_elements' => self::sanitizeStringList($structured['secondary_elements'] ?? array(), 12, 180),
			'other_elements' => self::sanitizeStringList($structured['other_elements'] ?? array(), 12, 180),
		);

		if (empty($out['key_points']) && empty($out['structured']['primary_elements'])) {
			return self::buildFallbackEmailUnderstanding($fallbackCleanBody);
		}

		return $out;
	}

	/**
	 * Sanitize a list of short strings.
	 *
	 * @param mixed $items Raw list
	 * @param int $maxItems Maximum number of items
	 * @param int $maxLen Maximum item length
	 * @return array<int,string>
	 */
	private static function sanitizeStringList($items, $maxItems, $maxLen)
	{
		$items = is_array($items) ? $items : array();
		$maxItems = max(0, (int) $maxItems);
		$maxLen = max(1, (int) $maxLen);
		$out = array();
		$seen = array();

		foreach ($items as $item) {
			$item = trim((string) $item);
			if ($item === '' || dol_strtolower($item) === 'null') continue;
			$item = preg_replace('/\s+/', ' ', $item);
			$item = trim((string) $item);
			if ($item === '') continue;
			if (dol_strlen($item) > $maxLen) {
				$item = dol_substr($item, 0, $maxLen);
				$item = rtrim($item, " \t\r\n,;:");
			}
			$key = dol_strtolower($item);
			if (!empty($seen[$key])) continue;
			$seen[$key] = 1;
			$out[] = $item;
			if (count($out) >= $maxItems) break;
		}

		return $out;
	}

	/**
	 * Normalize text to UTF-8 LF-only.
	 *
	 * @param string $text Text to normalize
	 * @return string
	 */
	public static function normalizeText($text)
	{
		return EmailCollector::normalizeMessageText($text);
	}

	/**
	 * Extract Message-ID from raw RFC822 header.
	 *
	 * @param string $header Raw RFC822 header
	 * @return string
	 * @deprecated Use EmailCollector::extractMessageIdFromHeader()
	 */
	public static function extractMessageIdFromHeader($header)
	{
		return EmailCollector::extractMessageIdFromHeader($header);
	}

	/**
	 * Extract unfolded RFC822 header value.
	 *
	 * @param string $header Raw RFC822 header
	 * @param string $fieldName Header field name
	 * @return string
	 * @deprecated Use EmailCollector::extractHeaderFieldValue()
	 */
	public static function extractHeaderFieldValue($header, $fieldName)
	{
		return EmailCollector::extractHeaderFieldValue($header, $fieldName);
	}

	/**
	 * Parse message-id list from References-like header.
	 *
	 * @param string $raw Raw References header
	 * @return array<int,string>
	 * @deprecated Use EmailCollector::extractHeaderMessageIds()
	 */
	public static function extractHeaderMessageIds($raw)
	{
		return EmailCollector::extractHeaderMessageIds($raw);
	}

	/**
	 * Normalize one RFC message identifier for comparisons.
	 *
	 * @param string $messageId Message identifier
	 * @return string
	 * @deprecated Use EmailCollector::normalizeMessageId()
	 */
	public static function normalizeMessageId($messageId)
	{
		return EmailCollector::normalizeMessageId($messageId);
	}

	/**
	 * Normalize and de-duplicate RFC message identifiers without changing order.
	 *
	 * @param array<int,string> $messageIds Message identifiers
	 * @return array<int,string>
	 * @deprecated Use EmailCollector::normalizeMessageIdList()
	 */
	public static function normalizeMessageIdList($messageIds)
	{
		return EmailCollector::normalizeMessageIdList($messageIds);
	}

	/**
	 * Build a stable technical thread key from RFC lineage.
	 *
	 * The oldest References entry is preferred because replies that are not
	 * consecutive still share it. This is only correlation metadata and never a
	 * business interpretation.
	 *
	 * @param string $messageId Current message identifier
	 * @param string $inReplyTo Direct parent identifier
	 * @param array<int,string> $references Reference lineage
	 * @return string
	 * @deprecated Use EmailCollector::buildThreadKey()
	 */
	public static function buildThreadKey($messageId, $inReplyTo, $references)
	{
		return EmailCollector::buildThreadKey($messageId, $inReplyTo, $references);
	}

	/**
	 * Build deterministic current/quoted scopes and a technical timeline.
	 *
	 * @param string $body Raw email body
	 * @param string $subject Current subject
	 * @param string $from Current sender
	 * @param string $date Current Date header
	 * @param string $messageId Current message identifier
	 * @param string $inReplyTo Direct parent identifier
	 * @param array<int,string> $references Reference lineage
	 * @return array<string,mixed>
	 * @deprecated Use EmailCollector::buildMessageScopesBasic()
	 */
	public static function buildMessageScopesBasic($body, $subject = '', $from = '', $date = '', $messageId = '', $inReplyTo = '', $references = array())
	{
		return EmailCollector::buildMessageScopesBasic($body, $subject, $from, $date, $messageId, $inReplyTo, $references);
	}

	/**
	 * Extract quoted message blocks with neutral RFC metadata.
	 *
	 * @param string $body Raw email body
	 * @param int $maxBlocks Maximum blocks
	 * @return array<int,array<string,mixed>>
	 * @deprecated Use EmailCollector::extractQuotedMessageBlocksBasic()
	 */
	public static function extractQuotedMessageBlocksBasic($body, $maxBlocks = 16)
	{
		return EmailCollector::extractQuotedMessageBlocksBasic($body, $maxBlocks);
	}


	/**
	 * Build compact quoted context snippet for auditing/context transfer.
	 *
	 * @param string $body Raw email body
	 * @param int $maxLen Maximum snippet length
	 * @return string
	 * @deprecated Use EmailCollector::extractQuotedThreadSnippetBasic()
	 */
	public static function extractQuotedThreadSnippetBasic($body, $maxLen = 1200)
	{
		return EmailCollector::extractQuotedThreadSnippetBasic($body, $maxLen);
	}

	/**
	 * Collect the author's text and the visible words in PDF attachments for a review of this email.
	 *
	 * @param array<string,mixed> $handoff EmailCleaner handoff
	 * @param array<int,array<string,mixed>> $layouts OCR results indexed by PDF attachment, in handoff order
	 * @return array<string,mixed> Email metadata, citable sources and their locations
	 * @deprecated Use EmailCollector::prepareReviewEvidence()
	 */
	public static function prepareReviewEvidence(array $handoff, array $layouts = array())
	{
		return EmailCollector::prepareReviewEvidence($handoff, $layouts);
	}

	/**
	 * Resolve the words cited by a reviewer into text and a bounding box on one PDF page.
	 *
	 * @param array<string,array<string,mixed>> $locations Word locations returned by prepareReviewEvidence
	 * @param mixed $zones Proposed regions with a role and an ordered list of line keys or inclusive word ranges
	 * @return array<int,array<string,mixed>> Verified regions with coordinates in thousandths of the page
	 * @deprecated Use EmailCollector::getReviewedPdfZones()
	 */
	public static function getReviewedPdfZones(array $locations, $zones)
	{
		return EmailCollector::getReviewedPdfZones($locations, $zones);
	}

	/**
	 * Prepare the author's text for a rich-text Agenda note while preserving its line breaks.
	 *
	 * @param string $body Plain text or HTML email
	 * @return string Escaped HTML suitable for the Agenda note filter
	 * @deprecated Use EmailCollector::getReplyNoteHtml()
	 */
	public static function getReplyNoteHtml($body)
	{
		return EmailCollector::getReplyNoteHtml($body);
	}

	/**
	 * Extract reply-only part with a conservative separator strategy.
	 *
	 * @param string $body Raw email body
	 * @return string
	 * @deprecated Use EmailCollector::extractReplyOnlyTextBasic()
	 */
	public static function extractReplyOnlyTextBasic($body)
	{
		return EmailCollector::extractReplyOnlyTextBasic($body);
	}

	/**
	 * Remove quoted history, conventional signature lines and noise identified by a cleaning pass.
	 * Only complete, literal passages can be removed. Unclassified text and any unprocessed tail survive.
	 *
	 * @param string $rawBody Message body
	 * @param array<int,array{type:string,text:string}> $segments Ordered, extractive AI segments
	 * @param string $sender Sender name and address, when supplied
	 * @return string Relevant verbatim text
	 */
	public static function cleanRelevantText($rawBody, array $segments = array(), $sender = '')
	{
		$body = EmailCollector::extractReplyOnlyTextBasic($rawBody);
		$noise = array('greeting', 'quoted_thread', 'signature', 'legal_disclaimer', 'environmental_notice', 'security_notice', 'social_footer', 'system_noise');
		$offset = 0;
		$kept = '';
		$keepFrom = 0;
		foreach ($segments as $segment) {
			$text = self::normalizeText($segment['text'] ?? '');
			if ($text === '') {
				continue;
			}
			$pos = strpos($body, $text, $offset);
			if ($pos === false) {
				continue;
			}
			$end = $pos + strlen($text);
			if (in_array($segment['type'] ?? '', $noise, true)
				&& ($pos === 0 || $body[$pos - 1] === "\n") && (!isset($body[$end]) || $body[$end] === "\n")) {
				$kept .= substr($body, $keepFrom, $pos - $keepFrom);
				$keepFrom = isset($body[$end]) ? $end + 1 : $end;
			}
			$offset = $end;
		}
		$kept .= substr($body, $keepFrom);
		$senderName = '';
		if ($sender !== '') {
			require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';
			$senderName = trim(CMailFile::getValidAddress($sender, 4, 0, 1), '" ');
		}
		$lines = array();
		$signature = false;
		foreach (explode("\n", $kept) as $line) {
			if (trim($line) === '--') {
				$signature = true;
				continue;
			}
			if ($signature && (($senderName !== '' && trim($line) === $senderName) || preg_match('~^(?:[^\s@]+@[^\s@]+|https?://\S+|(?:Tel[.: ]*|\+)\d[\d ().+-]{5,})$~iu', trim($line)))) {
				continue;
			}
			$signature = false;
			$lines[] = $line;
		}
		return trim(preg_replace("/\n(?:[ \t]*\n){2,}/", "\n\n", implode("\n", $lines)));
	}

	/**
	 * Decode JSON from AI output that may contain wrappers.
	 *
	 * @param string $raw Raw AI output
	 * @return array<string,mixed>|null
	 */
	private static function decodeJsonFromAiString($raw)
	{
		$raw = trim((string) $raw);
		if ($raw === '') return null;

		$decoded = json_decode($raw, true);
		if (is_array($decoded)) return $decoded;

		$first = strpos($raw, '{');
		$last = strrpos($raw, '}');
		if ($first === false || $last === false || $last <= $first) return null;

		$payload = dol_substr($raw, $first, $last - $first + 1, '8bit');
		$decoded = json_decode($payload, true);
		if (!is_array($decoded)) return null;

		return $decoded;
	}
}
