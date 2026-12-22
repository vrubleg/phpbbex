<?php
/**
*
* @package phpBB Gallery
* @copyright (c) 2009 nickvergessen
* @license GNU Public License
*
*/

if (!defined('IN_PHPBB'))
{
	exit;
}

class phpbb_gallery_upload
{
	/**
	* Objects: phpBB Upload, File, ExifData and Image-Functions
	*/
	private $upload = null;
	private $file = null;
	private $exif = null;
	private $tools = null;

	/**
	* Basic variables...
	*/
	public $loaded_files = 0;
	public $uploaded_files = 0;
	public $errors = [];
	public $images = [];
	public $image_data = [];
	public $array_id2row = [];
	private $album_id = 0;
	private $file_count = 0;
	private $file_limit = 0;
	private $image_num = 0;
	private $allow_comments = false;
	private $exif_status = false;
	private $exif_data = false;
	private $sent_quota_error = false;
	private $username = '';
	private $file_descriptions = [];
	private $file_names = [];
	private $file_rotating = [];

	/**
	* Constructor
	*/
	public function __construct($album_id, $num_files = 0)
	{
		global $user;

		if (!class_exists('fileupload'))
		{
			phpbb_gallery_url::_include('functions_upload', 'phpbb');
		}
		$this->upload = new fileupload('', self::get_allowed_types(), (4 * phpbb_gallery_config::get('max_filesize')));

		$this->tools = new phpbb_gallery_image_file();

		$this->album_id = (int) $album_id;
		$this->file_limit = (int) $num_files;
		$this->username = $user->data['username'];
	}

	/**
	* Upload and prepare an image file.
	*/
	public function upload_file($file_count)
	{
		if ($this->file_limit && ($this->uploaded_files >= $this->file_limit))
		{
			$this->quota_error();
			return false;
		}
		$this->file_count = (int) $file_count;
		$this->file = $this->upload->form_upload('image_file_' . $this->file_count);
		if (!$this->file->uploadname)
		{
			return false;
		}
		$this->exif_status = false;
		$this->exif_data = false;

		$image_id = $this->prepare_file();

		if ($image_id)
		{
			$this->uploaded_files++;
			$this->images[] = (int) $image_id;
		}
	}

	/**
	* Update image information in the database: name, description, status, ...
	*/
	public function update_image($image_id, $needs_approval = false)
	{
		global $config, $user;

		if ($this->file_limit && ($this->uploaded_files >= $this->file_limit))
		{
			$this->new_error($user->lang('UPLOAD_ERROR', $this->image_data[$image_id]['image_name'], $user->lang['QUOTA_REACHED']));
			return false;
		}
		$this->file_count = (int) $this->array_id2row[$image_id];

		$image_desc = utf8_normalize_nfc($this->get_description());
		if ((int) $config['max_post_chars'] > 0 && utf8_strlen($image_desc) > (int) $config['max_post_chars'])
		{
			$this->new_error($user->lang('UPLOAD_ERROR', $this->image_data[$image_id]['image_name'], $user->lang['DESC_TOO_LONG']));
			return false;
		}

		$message_parser             = new parse_message();
		$message_parser->message    = $image_desc;
		if ($message_parser->message)
		{
			$message_parser->parse(true, true, true, true, false, true, true, true);
		}

		$sql_ary = [
			'image_status'              => ($needs_approval) ? phpbb_gallery_image::STATUS_UNAPPROVED : phpbb_gallery_image::STATUS_APPROVED,
			'image_desc'                => $message_parser->message,
			'image_desc_uid'            => $message_parser->bbcode_uid,
			'image_desc_bitfield'       => $message_parser->bbcode_bitfield,
			'image_time'                => time() + $this->file_count,
		];
		$new_image_name = $this->get_name();
		if (($new_image_name != '') && ($new_image_name != $this->image_data[$image_id]['image_name']))
		{
			$sql_ary = array_merge($sql_ary, [
				'image_name'        => $new_image_name,
				'image_name_clean'  => utf8_clean_string($new_image_name),
			]);
		}

		// Rotate image
		if ($this->prepare_file_update($image_id))
		{
			$sql_ary = array_merge($sql_ary, [
				'image_exif_data'       => $this->exif_data,
				'image_has_exif'        => $this->exif_status,
			]);
		}

		global $db;

		$sql = 'UPDATE ' . GALLERY_IMAGES_TABLE . '
			SET ' . $db->sql_build_array('UPDATE', $sql_ary) . '
			WHERE image_id = ' . $image_id;
		$db->sql_query($sql);

		$this->uploaded_files++;

		return true;
	}

	/**
	* Prepare file on upload: rotate, resize and read exif
	*/
	public function prepare_file()
	{
		// Rename the file, move it to the correct location and set chmod
		$this->file->clean_filename('unique_ext'/*, $user->data['user_id'] . '_'*/);
		$this->file->move_file(substr(phpbb_gallery_url::path('upload_noroot'), 0, -1), false, false, CHMOD_ALL);
		if (!empty($this->file->error))
		{
			global $user;

			$this->file->remove();
			$this->new_error($user->lang('UPLOAD_ERROR', $this->file->uploadname, implode('<br>&raquo; ', $this->file->error)));
			return false;
		}
		@chmod($this->file->destination_file, 0777);

		if (in_array($this->file->extension, ['jpg', 'jpeg']))
		{
			$this->get_exif();
		}

		$this->tools->set_image_options(phpbb_gallery_config::get('max_filesize'), phpbb_gallery_config::get('max_height'), phpbb_gallery_config::get('max_width'));
		$this->tools->set_image_data($this->file->destination_file, '', $this->file->filesize, true);


		// Rotate the image
		if (phpbb_gallery_config::get('allow_rotate') && $this->get_rotating())
		{
			$this->tools->rotate_image($this->get_rotating(), phpbb_gallery_config::get('allow_resize'));
			if ($this->tools->rotated)
			{
				$this->file->height = $this->tools->image_size['height'];
				$this->file->width = $this->tools->image_size['width'];
			}
		}

		// Resize overside images
		if (($this->file->width > phpbb_gallery_config::get('max_width')) || ($this->file->height > phpbb_gallery_config::get('max_height')))
		{
			if (phpbb_gallery_config::get('allow_resize'))
			{
				$this->tools->resize_image(phpbb_gallery_config::get('max_width'), phpbb_gallery_config::get('max_height'));
				if ($this->tools->resized)
				{
					$this->file->height = $this->tools->image_size['height'];
					$this->file->width = $this->tools->image_size['width'];
				}
			}
			else
			{
				global $user;

				$this->file->remove();
				$this->new_error($user->lang('UPLOAD_ERROR', $this->file->uploadname, $user->lang['UPLOAD_IMAGE_SIZE_TOO_BIG']));
				return false;
			}
		}

		if ($this->file->filesize > (1.2 * phpbb_gallery_config::get('max_filesize')))
		{
			global $user;

			$this->file->remove();
			$this->new_error($user->lang('UPLOAD_ERROR', $this->file->uploadname, $user->lang['BAD_UPLOAD_FILE_SIZE']));
			return false;
		}

		if ($this->tools->rotated || $this->tools->resized)
		{
			$this->tools->write_image($this->file->destination_file, phpbb_gallery_config::get('jpg_quality'), true);
		}

		// Everything okay, now add the file to the database and return the image_id
		return $this->file_to_database();
	}

	/**
	* Prepare file on second upload step.
	* You can still rotate the image there.
	*/
	public function prepare_file_update($image_id)
	{
		if (($this->image_data[$image_id]['image_has_exif'] == phpbb_gallery_exif::AVAILABLE) ||
		 ($this->image_data[$image_id]['image_has_exif'] == phpbb_gallery_exif::UNKNOWN))
		{
			$update_exif = true;
			$this->get_exif(phpbb_gallery_url::path('upload') . $this->image_data[$image_id]['image_filename']);
		}

		$this->tools->set_image_options(phpbb_gallery_config::get('max_filesize'), phpbb_gallery_config::get('max_height'), phpbb_gallery_config::get('max_width'));
		$this->tools->set_image_data(phpbb_gallery_url::path('upload') . $this->image_data[$image_id]['image_filename'], '', 0, true);


		// Rotate the image
		if (phpbb_gallery_config::get('allow_rotate') && $this->get_rotating())
		{
			$this->tools->rotate_image($this->get_rotating(), phpbb_gallery_config::get('allow_resize'));
			if ($this->tools->rotated)
			{
				$this->tools->write_image($this->tools->image_source, phpbb_gallery_config::get('jpg_quality'), true);
				@unlink(phpbb_gallery_url::path('thumbnail') . $this->image_data[$image_id]['image_filename']);
				@unlink(phpbb_gallery_url::path('medium') . $this->image_data[$image_id]['image_filename']);
			}

		}

		if (isset($update_exif) && ($this->exif_status == phpbb_gallery_exif::DBSAVED))
		{
			return true;
		}
		return false;
	}

	/**
	* Insert the file into the database
	*/
	public function file_to_database()
	{
		global $user, $db;

		$image_name = str_replace("_", " ", utf8_substr($this->file->uploadname, 0, utf8_strrpos($this->file->uploadname, '.')));

		$sql_ary = [
			'image_name'            => $image_name,
			'image_name_clean'      => utf8_clean_string($image_name),
			'image_filename'        => $this->file->realname,
			'filesize_upload'       => $this->file->filesize,
			'image_time'            => time() + $this->file_count,
			'image_exif_data'       => $this->exif_data,
			'image_has_exif'        => $this->exif_status,

			'image_user_id'         => $user->data['user_id'],
			'image_user_colour'     => $user->data['user_colour'],
			'image_username'        => $this->username,
			'image_username_clean'  => utf8_clean_string($this->username),
			'image_user_ip'         => $user->ip,

			'image_album_id'        => $this->album_id,
			'image_status'          => phpbb_gallery_image::STATUS_ORPHAN,
			'image_allow_comments'  => $this->allow_comments,
			'image_desc'            => '',
			'image_desc_uid'        => '',
			'image_desc_bitfield'   => '',
		];

		$sql = 'INSERT INTO ' . GALLERY_IMAGES_TABLE . ' ' . $db->sql_build_array('INSERT', $sql_ary);
		$db->sql_query($sql);

		$image_id = (int) $db->sql_nextid();
		$this->image_data[$image_id] = $sql_ary;

		return $image_id;
	}

	/**
	* Delete orphan uploaded files, which are older than half an hour...
	*/
	static public function prune_orphan($time = 0)
	{
		global $db;
		$prunetime = (int) ($time ?: (time() - 1800));

		$sql = 'SELECT image_id, image_filename
			FROM ' . GALLERY_IMAGES_TABLE . '
			WHERE image_status = ' . phpbb_gallery_image::STATUS_ORPHAN . '
				AND image_time < ' . $prunetime;
		$result = $db->sql_query($sql);
		$images = $filenames = [];
		while ($row = $db->sql_fetchrow($result))
		{
			$images[] = (int) $row['image_id'];
			$filenames[(int) $row['image_id']] = $row['image_filename'];
		}
		$db->sql_freeresult($result);

		if ($images)
		{
			phpbb_gallery_image::delete_images($images, $filenames, false);
		}
	}

	public function quota_error()
	{
		if ($this->sent_quota_error) return;

		global $user;
		$this->new_error($user->lang('USER_REACHED_QUOTA_SHORT', $this->file_limit));
		$this->sent_quota_error = true;
	}

	public function new_error($error_msg)
	{
		$this->errors[] = $error_msg;
	}

	public function set_file_limit($num_files)
	{
		$this->file_limit = (int) $num_files;
	}

	public function set_username($username)
	{
		$this->username = $username;
	}

	public function set_rotating($data)
	{
		$this->file_rotating = array_map('intval', $data);
	}

	public function set_allow_comments($value)
	{
		$this->allow_comments = $value;
	}

	public function set_descriptions($descs)
	{
		$this->file_descriptions = $descs;
	}

	public function set_names($names)
	{
		$this->file_names = $names;
	}

	public function set_image_num($num)
	{
		$this->image_num = (int) $num;
	}

	public function use_same_name($use_same_name)
	{
		if ($use_same_name)
		{
			$image_name = $this->file_names[0];
			$image_desc = $this->file_descriptions[0];
			for ($i = 0; $i < sizeof($this->file_names); $i++)
			{
				$this->file_names[$i] = str_replace('{NUM}', ($this->image_num + $i), $image_name);
				$this->file_descriptions[$i] = str_replace('{NUM}', ($this->image_num + $i), $image_desc);
			}
		}
	}

	public function get_exif($path = false)
	{
		$path = ($path === false) ? $this->file->destination_file : $path;

		// Read exif data from file
		$exif = new phpbb_gallery_exif($path);
		$exif->read();
		$this->exif_status = $exif->status;
		$this->exif_data = $exif->serialized;
		unset($exif);
	}

	public function get_rotating()
	{
		if (($this->file_rotating[$this->file_count] % 90) != 0)
		{
			return 0;
		}
		return $this->file_rotating[$this->file_count];
	}

	public function get_name()
	{
		return utf8_normalize_nfc($this->file_names[$this->file_count]);
	}

	public function get_description()
	{
		if (!isset($this->file_descriptions[$this->file_count]))
		{
			// If the template is still outdated, you'd get a general error later...
			return '';
		}
		return utf8_normalize_nfc($this->file_descriptions[$this->file_count]);
	}

	public function get_images($uploaded_ids)
	{
		global $db, $user;

		if (!$uploaded_ids || count($uploaded_ids) > $this->file_limit)
		{
			return false;
		}

		$image_ids = [];
		foreach ($uploaded_ids as $row => $check)
		{
			$image_id = (int) $check;
			if (!$image_id || isset($image_ids[$image_id]) || !hash_equals($this->upload_check($image_id), $check))
			{
				return false;
			}
			$image_ids[$image_id] = $row;
		}

		$sql = 'SELECT *
			FROM ' . GALLERY_IMAGES_TABLE . '
			WHERE image_status = ' . phpbb_gallery_image::STATUS_ORPHAN . '
				AND image_album_id = ' . $this->album_id . '
				AND image_user_id = ' . (int) $user->data['user_id'] . '
				AND ' . $db->sql_in_set('image_id', array_keys($image_ids));
		$result = $db->sql_query($sql);

		while ($row = $db->sql_fetchrow($result))
		{
			$this->images[] = (int) $row['image_id'];
			$this->image_data[(int) $row['image_id']] = $row;
			$this->loaded_files++;
		}
		$db->sql_freeresult($result);
		$this->array_id2row = $image_ids;
		return $this->loaded_files == count($uploaded_ids);
	}

	/**
	* Get an array of allowed file types or file extensions
	*/
	static public function get_allowed_types($get_types = false)
	{
		global $user;

		$extensions = $types = [];
		if (phpbb_gallery_config::get('allow_jpg'))
		{
			$types[] = $user->lang['FILETYPES_JPG'];
			$extensions[] = 'jpg';
			$extensions[] = 'jpeg';
		}
		if (phpbb_gallery_config::get('allow_gif'))
		{
			$types[] = $user->lang['FILETYPES_GIF'];
			$extensions[] = 'gif';
		}
		if (phpbb_gallery_config::get('allow_png'))
		{
			$types[] = $user->lang['FILETYPES_PNG'];
			$extensions[] = 'png';
		}
		if (phpbb_gallery_config::get('allow_webp') && function_exists('imagecreatefromwebp') && function_exists('imagewebp'))
		{
			$types[] = $user->lang['FILETYPES_WEBP'];
			$extensions[] = 'webp';
		}
		return ($get_types) ? $types : $extensions;
	}

	// Guests share a user ID, so bind each upload to its session as well.
	private function upload_check($image_id)
	{
		global $user;

		return $image_id . '$' . hash_hmac('sha256', "gallery:{$this->album_id}:$image_id:{$user->session_id}", $user->data['user_form_salt']);
	}

	public function generate_hidden_fields()
	{
		$checks = [];
		foreach ($this->images as $image_id)
		{
			$checks[] = $this->upload_check($image_id);
		}
		return $checks;
	}
}
