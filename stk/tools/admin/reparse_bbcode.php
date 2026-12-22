<?php
/**
* @package phpBBex Support Toolkit
* @copyright (c) 2015 phpBB Group, Vegalogic Software
* @license GNU Public License
*/

if (!defined('IN_PHPBB'))
{
	exit;
}

// The bbcode reparse types
define('BBCODE_REPARSE_POSTS', 0);
define('BBCODE_REPARSE_PMS', 1);
define('BBCODE_REPARSE_SIGS', 2);

class reparse_bbcode
{
	/**
	* The message parser object
	*/
	var $message_parser = null;

	/**
	* Contains the entry that is currently being reparsed
	*/
	var $data = [];

	/**
	* BBCode options
	*/
	var $flags = [
		'enable_bbcode'     => false,
		'enable_magic_url'  => false,
		'enable_smilies'    => false,
		'img_status'        => false,
		'flash_status'      => false,
		'enable_urls'       => false,
	];

	/**
	* Number of posts to be parsed per run
	*/
	var $step_size = 500;

	/**
	* Tool overview page
	*/
	function display_options()
	{
		return [
			'title' => 'REPARSE_BBCODE',
			'vars'  => [
				'legend1'           => 'REPARSE_BBCODE',
				'reparseids'        => ['lang'  => 'REPARSE_POST_IDS', 'type' => 'textarea:3:255', 'explain' => 'true'],
				'reparsepms'        => ['lang' => 'REPARSE_PM_IDS', 'type' => 'textarea:3:255', 'explain' => 'true'],
			],
		];
	}

	/**
	* Run the tool
	*/
	function run_tool()
	{
		global $db, $user;
		// Prevent some errors from missing language strings.
		$user->add_lang('posting');

		// Define some vars that we'll need
		$reparse_id         = request_var('reparseids', '');
		$reparse_pm_id      = request_var('reparsepms', '');
		$mode               = request_var('mode', BBCODE_REPARSE_POSTS);
		$step               = request_var('step', 0);

		// If post IDs or PM IDs were specified, we need to make sure the list is valid.
		$reparse_posts = [];
		$reparse_pms = [];

		if ($reparse_id !== '')
		{
			$reparse_posts = preg_split('#[,\s]+#', trim($reparse_id), -1, PREG_SPLIT_NO_EMPTY);

			if (!sizeof($reparse_posts))
			{
				trigger_error('REPARSE_IDS_INVALID');
			}

			$reparse_posts = array_map('intval', $reparse_posts);
		}

		if ($reparse_pm_id !== '')
		{
			$reparse_pms = preg_split('#[,\s]+#', trim($reparse_pm_id), -1, PREG_SPLIT_NO_EMPTY);

			if (!sizeof($reparse_pms))
			{
				trigger_error('REPARSE_IDS_INVALID');
			}

			$reparse_pms = array_map('intval', $reparse_pms);
		}

		// The message parser
		require_once(PHPBB_ROOT_PATH . 'includes/message_parser.php');

		// Explicit IDs are handled in this request, without starting a board-wide pass.
		if ($reparse_posts || $reparse_pms)
		{
			foreach (array_unique($reparse_posts) as $post_id)
			{
				$this->_reparse_post($post_id);
			}

			foreach (array_unique($reparse_pms) as $msg_id)
			{
				$this->_reparse_pm($msg_id);
			}

			trigger_error($user->lang['REPARSE_BBCODE_COMPLETE']);
		}

		switch ($mode)
		{
			case BBCODE_REPARSE_POSTS:
				$table = POSTS_TABLE;
				$id_column = 'post_id';
			break;

			case BBCODE_REPARSE_PMS:
				$table = PRIVMSGS_TABLE;
				$id_column = 'msg_id';
			break;

			case BBCODE_REPARSE_SIGS:
				$table = USERS_TABLE;
				$id_column = 'user_id';
			break;

			default:
				trigger_error('NO_MODE', E_USER_ERROR);
		}

		$curr_id = request_var('after_id', 0);
		$sql = "SELECT $id_column FROM $table
			WHERE $id_column > " . $curr_id .
			(($mode == BBCODE_REPARSE_SIGS) ? " AND user_sig <> ''" : '') . "
			ORDER BY $id_column";
		$result = $db->sql_query_limit($sql, $this->step_size);
		$batch  = $db->sql_fetchrowset($result);
		$db->sql_freeresult($result);

		// Walk through the batch
		foreach ($batch as $row)
		{
			$curr_id = (int) $row[$id_column];
			switch ($mode)
			{
				case BBCODE_REPARSE_POSTS:
					$this->_reparse_post($curr_id);
				break;

				case BBCODE_REPARSE_PMS:
					$this->_reparse_pm($curr_id);
				break;

				case BBCODE_REPARSE_SIGS:
					$this->_reparse_sig($curr_id);
				break;
			}
		}

		if (sizeof($batch) < $this->step_size)
		{
			if ($mode == BBCODE_REPARSE_SIGS)
			{
				trigger_error($user->lang['REPARSE_BBCODE_COMPLETE']);
			}
			$this->_next_step(0, $mode, true);
		}
		else
		{
			$this->_next_step($step, $mode, false, $curr_id);
		}
	}

	/**
	* Move the tool to the next step
	* @param Integer $step The current step
	* @param Integer $mode The current reparse mode
	* @param Boolean $next_mode Move to the next reparse type
	* @param Integer $after_id Last processed ID when continuing the current pass
	*/
	function _next_step($step, $mode, $next_mode = false, $after_id = 0)
	{
		global $template, $user;

		$_next_mode = ($next_mode === false) ? $mode : ++$mode;
		$_next_step = ($next_mode === false) ? ++$step : 0;

		// Create the redirect params
		$params = [
			'c'         => 'admin',
			't'         => 'reparse_bbcode',
			'submit'    => true,
			'mode'      => $_next_mode,
			'step'      => $_next_step,
		];

		if ($after_id)
		{
			$params['after_id'] = $after_id;
		}

		meta_refresh(1, append_sid(STK_ROOT_PATH . 'index.php', $params));
		$template->assign_var('U_BACK_TOOL', false);

		if ($next_mode === false)
		{
			trigger_error(user_lang('REPARSE_BBCODE_PROGRESS', ($step - 1), $step));
		}
		else
		{
			trigger_error(user_lang('REPARSE_BBCODE_SWITCH_MODE', $mode));
		}
	}

	function _set_parser_flags()
	{
		global $config;

		$this->flags['enable_bbcode']       = $config['allow_bbcode'] && $this->data['enable_bbcode'];
		$this->flags['enable_magic_url']    = $config['allow_post_links'] && $this->data['enable_magic_url'];
		$this->flags['enable_smilies']      = $config['allow_smilies'] && $this->data['enable_smilies'];
		$this->flags['img_status']          = (bool) $config['allow_bbcode'];
		$this->flags['flash_status']        = $config['allow_bbcode'] && $config['allow_post_flash'];
		$this->flags['enable_urls']         = (bool) $config['allow_post_links'];
	}

	/**
	* Poll text shares the first post's UID and bitfield.
	*/
	function _reparse_poll_text($text, $bitfield)
	{
		$parser = new parse_message($text);
		$parser->bbcode_uid = $this->message_parser->bbcode_uid;
		$this->_clean_message($parser, $this->data['bbcode_uid']);
		$errors = $parser->parse($this->flags['enable_bbcode'], $this->flags['enable_magic_url'], $this->flags['enable_smilies'], $this->flags['img_status'], false, false, $this->flags['enable_urls'], true, 'poll');
		if ($errors)
		{
			return false;
		}

		$bitfield->merge(new bitfield($parser->bbcode_bitfield));
		return $parser->message;
	}

	/**
	* Prepare the text and parser fields shared by posts and private messages.
	*/
	function _reparse_message($text_column)
	{
		$this->_set_parser_flags();
		$this->message_parser = new parse_message($this->data[$text_column]);
		$this->_clean_message($this->message_parser, $this->data['bbcode_uid']);
		$errors = $this->message_parser->parse($this->flags['enable_bbcode'], $this->flags['enable_magic_url'], $this->flags['enable_smilies'], $this->flags['img_status'], $this->flags['flash_status'], true, $this->flags['enable_urls']);
		if ($errors)
		{
			return false;
		}


		return [
			$text_column        => $this->message_parser->message,
			'bbcode_uid'        => $this->message_parser->bbcode_uid,
			'bbcode_bitfield'   => $this->message_parser->bbcode_bitfield,
		];
	}

	function _reparse_pm($msg_id)
	{
		global $db;

		$db->sql_transaction('begin');
		$sql = 'SELECT message_text, bbcode_uid, enable_bbcode, enable_magic_url, enable_smilies
			FROM ' . PRIVMSGS_TABLE . '
			WHERE msg_id = ' . (int) $msg_id . ' FOR UPDATE';
		$result = $db->sql_query($sql);
		$this->data = $db->sql_fetchrow($result);
		$db->sql_freeresult($result);

		if ($this->data)
		{
			$pm_data = $this->_reparse_message('message_text');
			if ($pm_data === false)
			{
				$db->sql_transaction('rollback');
				return;
			}

			$sql = 'UPDATE ' . PRIVMSGS_TABLE . ' SET ' . $db->sql_build_array('UPDATE', $pm_data) . '
				WHERE msg_id = ' . (int) $msg_id;
			$db->sql_query($sql);
		}
		$db->sql_transaction('commit');
	}

	function _reparse_post($post_id)
	{
		global $db;

		$db->sql_transaction('begin');
		$sql = 'SELECT p.post_id, p.post_text, p.post_subject, p.poster_id, p.bbcode_uid,
				p.enable_bbcode, p.enable_magic_url, p.enable_smilies,
				t.topic_id, t.topic_first_post_id, t.poll_title, f.forum_id, f.enable_indexing
			FROM ' . POSTS_TABLE . ' p
			JOIN ' . TOPICS_TABLE . ' t ON t.topic_id = p.topic_id
			JOIN ' . FORUMS_TABLE . ' f ON f.forum_id = t.forum_id
			WHERE p.post_id = ' . (int) $post_id . ' FOR UPDATE';
		$result = $db->sql_query($sql);
		$this->data = $db->sql_fetchrow($result);
		$db->sql_freeresult($result);
		if (!$this->data)
		{
			$db->sql_transaction('commit');
			return;
		}

		$post_data = $this->_reparse_message('post_text');
		if ($post_data === false)
		{
			$db->sql_transaction('rollback');
			return;
		}

		if ($this->data['post_id'] == $this->data['topic_first_post_id'] && $this->data['poll_title'] !== '')
		{
			$bitfield = new bitfield($post_data['bbcode_bitfield']);
			$topic_id = (int) $this->data['topic_id'];
			$title = $this->_reparse_poll_text($this->data['poll_title'], $bitfield);
			if ($title === false || utf8_strlen($title) > 255)
			{
				$db->sql_transaction('rollback');
				return;
			}

			$sql = 'SELECT poll_option_id, poll_option_text FROM ' . POLL_OPTIONS_TABLE . '
				WHERE topic_id = ' . $topic_id . ' FOR UPDATE';
			$result = $db->sql_query($sql);
			$options = $db->sql_fetchrowset($result);
			$db->sql_freeresult($result);

			$changed_options = [];
			foreach ($options as $option)
			{
				$text = $this->_reparse_poll_text($option['poll_option_text'], $bitfield);
				if ($text === false)
				{
					$db->sql_transaction('rollback');
					return;
				}

				if ($text !== $option['poll_option_text'])
				{
					$changed_options[(int) $option['poll_option_id']] = $text;
				}
			}

			$sql = 'UPDATE ' . TOPICS_TABLE . " SET poll_title = '" . $db->sql_escape($title) . "'
				WHERE topic_id = " . $topic_id;
			$db->sql_query($sql);

			foreach ($changed_options as $option_id => $text)
			{
				$sql = 'UPDATE ' . POLL_OPTIONS_TABLE . " SET poll_option_text = '" . $db->sql_escape($text) . "'
					WHERE topic_id = " . $topic_id . ' AND poll_option_id = ' . $option_id;
				$db->sql_query($sql);
			}
			$post_data['bbcode_bitfield'] = $bitfield->get_base64();
		}

		$sql = 'UPDATE ' . POSTS_TABLE . ' SET ' . $db->sql_build_array('UPDATE', $post_data) . '
			WHERE post_id = ' . (int) $this->data['post_id'];
		$db->sql_query($sql);
		$db->sql_transaction('commit');

		if ($this->data['enable_indexing'])
		{
			require_once(PHPBB_ROOT_PATH . 'includes/search/fulltext_mysql.php');
			$search = new fulltext_mysql();
			$search->index('edit', $this->data['post_id'], $this->message_parser->message, $this->data['post_subject'], $this->data['poster_id'], $this->data['forum_id']);
		}
	}

	function _reparse_sig($user_id)
	{
		global $db, $user, $config;

		$db->sql_transaction('begin');
		$sql = 'SELECT user_sig, user_sig_bbcode_uid, user_options
			FROM ' . USERS_TABLE . "
			WHERE user_sig <> '' AND user_id = " . (int) $user_id . ' FOR UPDATE';
		$result = $db->sql_query($sql);
		$row = $db->sql_fetchrow($result);
		$db->sql_freeresult($result);

		if ($row)
		{
			$parser = new parse_message($row['user_sig']);
			$this->_clean_message($parser, $row['user_sig_bbcode_uid']);
			$enable_bbcode = $config['allow_sig_bbcode'] && $user->optionget('sig_bbcode', $row['user_options']);
			$enable_urls = $config['allow_sig_links'] && $user->optionget('sig_links', $row['user_options']);
			$enable_smilies = $config['allow_sig_smilies'] && $user->optionget('sig_smilies', $row['user_options']);
			$errors = $parser->parse($enable_bbcode, $enable_urls, $enable_smilies, $config['allow_sig_img'], $config['allow_sig_flash'], true, $config['allow_sig_links'], true, 'sig');
			if (!$errors && utf8_strlen($parser->message) <= 500)
			{
				$sig_data = [
					'user_sig'                 => $parser->message,
					'user_sig_bbcode_uid'      => $parser->bbcode_uid,
					'user_sig_bbcode_bitfield' => $parser->bbcode_bitfield,
				];
				$sql = 'UPDATE ' . USERS_TABLE . ' SET ' . $db->sql_build_array('UPDATE', $sig_data) . '
					WHERE user_id = ' . (int) $user_id;
				$db->sql_query($sql);
			}
		}
		$db->sql_transaction('commit');
	}

	/**
	* This method will return the given message into its state as it would have
	* been just *after* request_var.
	* It expects the parse_message object related to this post but the object
	* should only be filled, no changes should be made before this call
	* @param Object &$parser the parser object
	*/
	function _clean_message(&$parser, $bbcode_uid)
	{
		// Format the content as if it where *INSIDE* the posting field.
		$parser->decode_message($bbcode_uid);
		$message = html_entity_decode($parser->message,  ENT_COMPAT, 'UTF-8');

		// Now we'll *request_var* the post
		set_var($message, $message, 'string', true);
		$message = utf8_normalize_nfc($message);

		// Update the parser
		$parser->message = $message;
	}
}
