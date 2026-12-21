<?php
/**
* @package phpBBex
* @copyright (c) 2015 phpBB Group, Vegalogic Software
* @license GNU Public License
*/

if (!defined('IN_PHPBB'))
{
	exit;
}

$post_need_approval = (!$auth->acl_get('f_noapprove', $data['forum_id']) && !$auth->acl_get('m_approve', $data['forum_id']));
if (($mode != 'reply' && $mode != 'quote') || $post_need_approval) return;

// Get merging data
$sql = 'SELECT f.*, t.*, p.* FROM ' . POSTS_TABLE . ' p, ' . TOPICS_TABLE . ' t, ' . FORUMS_TABLE . ' f
	WHERE p.post_id = t.topic_last_post_id
		AND t.topic_id = ' . (int) $topic_id . "
		AND (f.forum_id = t.forum_id
				OR f.forum_id = {$forum_id})";

$result = $db->sql_query($sql);
$merge_post_data = $db->sql_fetchrow($result);
$db->sql_freeresult($result);

// A stale topic_last_post_id must not prevent a regular reply.
if (!$merge_post_data)
{
	return;
}

$merge_post_id = $merge_post_data['post_id'];

// Should we do merging?
$do_merge = ($merge_post_data['poster_id'] == $user->data['user_id']) && !$merge_post_data['post_edit_locked'];
$do_merge = $do_merge && ((int) $config['max_post_chars'] == 0 || (utf8_strlen($merge_post_data['post_text']) + utf8_strlen($addon_for_merge) + 200) <= (int) $config['max_post_chars']);
if ($user->data['is_registered'])
{
	$do_merge = $do_merge && request_var('do_merge', false);
}
else
{
	$do_merge = $do_merge && ($current_time - $merge_post_data['topic_last_post_time']) < intval($config['merge_interval']) * 3600;
	$do_merge = $do_merge && $user->data['browser_id'] == $merge_post_data['poster_browser_id'];
}
$do_merge = $do_merge && !$message_parser->attachment_limit_exceeded($forum_id, $merge_post_id);

if (!$do_merge) { return; }

// Decode text for update properly
$merge_parser = new parse_message($merge_post_data['post_text']);
$merge_parser->decode_message($merge_post_data['bbcode_uid']);
$merge_parser->message = html_entity_decode($merge_parser->message, ENT_COMPAT, 'UTF-8');

// Handle with inline attachments
if (!empty($data['attachment_data']))
{
	$count = count($data['attachment_data']);
	$merge_parser->message = preg_replace_callback('#\[attachment=([0-9]+)\](.*?)\[\/attachment\]#', function ($m) use ($count) {
		return '[attachment=' . ($m[1] + $count) . ']' . $m[2] .'[/attachment]';
	}, $merge_parser->message);
}

// Make sure the message is safe
set_var($merge_parser->message, $merge_parser->message, 'string', true);

// Merge posts
$subject = $post_data['post_subject'];
$separator = "\n\n[upd=" . $current_time . ']' . $subject . "[/upd]\n";
$merge_parser->message .= $separator . $addon_for_merge;

if ($merge_post_data['bbcode_uid'] !== '')
{
	$merge_parser->bbcode_uid = $merge_post_data['bbcode_uid'];
}

// Fall back to a regular reply if parsing the combined message fails.
$merge_errors = $merge_parser->parse($merge_post_data['enable_bbcode'], $merge_post_data['enable_magic_url'], $merge_post_data['enable_smilies']);
if ($merge_errors)
{
	return;
}

// The poll title and options share the first post's BBCode bitfield.
if ($merge_post_id == $merge_post_data['topic_first_post_id'] && $merge_post_data['poll_title'] !== '')
{
	$bitfield = new bitfield($merge_post_data['bbcode_bitfield']);
	$bitfield->merge(new bitfield($merge_parser->bbcode_bitfield));
	$merge_parser->bbcode_bitfield = $bitfield->get_base64();
}

$poster_id = (int) $merge_post_data['poster_id'];

// Prepare post data for update
$sql_data[POSTS_TABLE]['sql'] = [
	'bbcode_uid'        => $merge_parser->bbcode_uid,
	'bbcode_bitfield'   => $merge_parser->bbcode_bitfield,
	'post_text'         => $merge_parser->message,
	'post_merged'       => $current_time,
	'post_attachment'   => (!empty($data['attachment_data'])) ? 1 : ($merge_post_data['post_attachment'] ? 1 : 0),
];

$sql_data[TOPICS_TABLE]['sql'] = [
	'topic_last_post_id'        => $merge_post_id,
	'topic_last_poster_id'      => $poster_id,
	'topic_last_poster_name'    => (!$user->data['is_registered'] && $post_data['username']) ? $post_data['username'] : (($user->data['user_id'] != ANONYMOUS) ? $user->data['username'] : ''),
	'topic_last_poster_colour'  => ($user->data['user_id'] != ANONYMOUS) ? $user->data['user_colour'] : '',
	'topic_last_post_subject'   => utf8_normalize_nfc($merge_post_data['post_subject']),
	'topic_last_post_time'      => $current_time,
	'topic_attachment'          => (!empty($data['attachment_data']) || (isset($merge_post_data['topic_attachment']) && $merge_post_data['topic_attachment'])) ? 1 : 0,
];

$sql_data[FORUMS_TABLE]['sql'] = [
	'forum_last_post_id'        => $merge_post_id,
	'forum_last_post_subject'   => utf8_normalize_nfc($merge_post_data['post_subject']),
	'forum_last_post_time'      => $current_time,
	'forum_last_poster_id'      => $poster_id,
	'forum_last_poster_name'    => (!$user->data['is_registered'] && $post_data['username']) ? $post_data['username'] : (($user->data['user_id'] != ANONYMOUS) ? $user->data['username'] : ''),
	'forum_last_poster_colour'  => ($user->data['user_id'] != ANONYMOUS) ? $user->data['user_colour'] : '',
];

// Update post information - submit merged post
$sql = 'UPDATE ' . POSTS_TABLE . ' SET ' . $db->sql_build_array('UPDATE', $sql_data[POSTS_TABLE]['sql']) . " WHERE post_id = {$merge_post_id}";
$db->sql_query($sql);

$sql = 'UPDATE ' . TOPICS_TABLE . ' SET ' . $db->sql_build_array('UPDATE', $sql_data[TOPICS_TABLE]['sql']) . " WHERE topic_id = {$topic_id}";
$db->sql_query($sql);

$sql = 'UPDATE ' . FORUMS_TABLE . ' SET ' . $db->sql_build_array('UPDATE', $sql_data[FORUMS_TABLE]['sql']) . "  WHERE forum_id = {$forum_id}";
$db->sql_query($sql);

// Submit Attachments
if (!empty($data['attachment_data']))
{
	$space_taken = $files_added = 0;
	$orphan_rows = [];

	foreach ($data['attachment_data'] as $pos => $attach_row)
	{
		$orphan_rows[(int) $attach_row['attach_id']] = [];
	}

	if (sizeof($orphan_rows))
	{
		$sql = 'SELECT attach_id, filesize, physical_filename
			FROM ' . ATTACHMENTS_TABLE . '
			WHERE ' . $db->sql_in_set('attach_id', array_keys($orphan_rows)) . '
				AND in_message = 0
				AND is_orphan = 1
				AND poster_id = ' . $user->data['user_id'];
		$result = $db->sql_query($sql);

		$orphan_rows = [];
		while ($row = $db->sql_fetchrow($result))
		{
			$orphan_rows[$row['attach_id']] = $row;
		}
		$db->sql_freeresult($result);
	}

	foreach ($data['attachment_data'] as $pos => $attach_row)
	{
		if ($attach_row['is_orphan'] && !in_array($attach_row['attach_id'], array_keys($orphan_rows)))
		{
			continue;
		}

		if (!$attach_row['is_orphan'])
		{
			// update entry in db if attachment already stored in db and filespace
			$sql = 'UPDATE ' . ATTACHMENTS_TABLE . "
				SET attach_comment = '" . $db->sql_escape($attach_row['attach_comment']) . "'
				WHERE attach_id = " . (int) $attach_row['attach_id'] . '
					AND post_msg_id = ' . (int) $merge_post_id . '
					AND in_message = 0
					AND is_orphan = 0';
			$db->sql_query($sql);
		}
		else
		{
			// insert attachment into db
			if (!@file_exists(PHPBB_ROOT_PATH . UPLOADS_PATH . '/' . basename($orphan_rows[$attach_row['attach_id']]['physical_filename'])))
			{
				continue;
			}

			$space_taken += $orphan_rows[$attach_row['attach_id']]['filesize'];
			$files_added++;

			$attach_sql = [
				'post_msg_id'       => $merge_post_id,
				'topic_id'          => $topic_id,
				'is_orphan'         => 0,
				'poster_id'         => $poster_id,
				'attach_comment'    => $attach_row['attach_comment'],
			];

			$sql = 'UPDATE ' . ATTACHMENTS_TABLE . ' SET ' . $db->sql_build_array('UPDATE', $attach_sql) . '
				WHERE attach_id = ' . $attach_row['attach_id'] . '
					AND in_message = 0
					AND is_orphan = 1
					AND poster_id = ' . $user->data['user_id'];
			$db->sql_query($sql);
		}
	}

	if ($space_taken && $files_added)
	{
		set_config('upload_dir_size', $config['upload_dir_size'] + $space_taken, true);
		set_config('num_files', $config['num_files'] + $files_added, true);
	}
}

// Index message contents
if ($merge_post_data['enable_indexing'])
{
	require_once(PHPBB_ROOT_PATH . 'includes/search/fulltext_mysql.php');
	$search = new fulltext_mysql();
	$search->index('edit', $merge_post_id, $merge_parser->message, $subject, $poster_id, $forum_id);
}

// Mark the topic read
mark_read_topic($topic_id, $current_time);

// Send Notifications
if ($auth->acl_get('f_noapprove', $data['forum_id']) || $auth->acl_get('m_approve', $data['forum_id']))
{
	user_notification($mode, $subject, $data['topic_title'], $data['forum_name'], $data['forum_id'], $data['topic_id'], $merge_post_id);
}

//Generate redirection URL and redirecting
$redirect_url = append_sid(PHPBB_ROOT_PATH . 'viewtopic.php', 't=' . $topic_id . '&amp;p=' . $merge_post_id) . '#p' . $merge_post_id;

if ($auth->acl_get('f_noapprove', $merge_post_data['forum_id']) || $auth->acl_get('m_approve', $merge_post_data['forum_id']))
{
	redirect($redirect_url);
}

meta_refresh(3, $redirect_url);

$message = $user->lang['POST_STORED_MOD'];
$message .= '<br><br>' . sprintf($user->lang['RETURN_FORUM'], '<a href="' . append_sid(PHPBB_ROOT_PATH . 'viewforum.php', 'f=' . $merge_post_data['forum_id']) . '">', '</a>');
trigger_error($message);
