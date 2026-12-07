<?php
declare(strict_types=1);
namespace Phonics\Render;

/**
 * Reader for AngelCode BMFont descriptions in their text, XML, JSON and binary forms.
 *
 * Every form reads into the same shape: the line metrics, the page images, each character's place on its page and
 * its offsets and advance in source pixels, and the kerning pairs. BitmapFont turns that into glyphs.
 */
final class BMFont
{
	/** Fields of a character record, in the binary form's order. */
	private const CHAR = ['id', 'x', 'y', 'width', 'height', 'xoffset', 'yoffset', 'xadvance', 'page', 'chnl'];

	/**
	 * Tell whether bytes hold a BMFont description rather than a Tiled tileset.
	 *
	 * @param string $bytes The file's contents.
	 * @return bool True for the binary form, a text form starting with an info or common line, XML with a font root,
	 * or JSON with common and chars sections.
	 */
	public static function recognizes(string $bytes): bool
	{
		if(str_starts_with($bytes, 'BMF'))
		{
			return true;
		}

		$start = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $bytes) ?? '');

		if(preg_match('/^(info|common)\s/', $start) || preg_match(
			'/^(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*<font[\s>]/s'
			, $start
		)){
			return true;
		}

		if(!str_starts_with($start, '{'))
		{
			return false;
		}

		$data = json_decode($start, true);

		return is_array($data) && isset($data['common'], $data['chars']);
	}

	/**
	 * Read a BMFont description in any of its four forms.
	 *
	 * @param string $bytes The file's contents.
	 * @return array<string,mixed> 'common' with the line height and baseline in source pixels, 'pages' with the
	 * page files by page number, 'chars' with the character records and 'kernings' with the kerning pairs.
	 */
	public static function parse(string $bytes): array
	{
		if(str_starts_with($bytes, "\xEF\xBB\xBF")) $bytes = substr($bytes, 3);

		$start = ltrim($bytes);
		$font = match(true)
		{
			str_starts_with($bytes, 'BMF') => self::binary($bytes),
			str_starts_with($start, '{') => self::json($bytes),
			str_starts_with($start, '<') => self::xml($bytes),
			default => self::text($bytes),
		};

		return self::validate($font);
	}

	/**
	 * Read the text form: one tag a line followed by key=value pairs, with quoted strings.
	 *
	 * @param string $bytes The file's contents.
	 * @return array<string,mixed> Sections as parse() returns them, before validation.
	 */
	private static function text(string $bytes): array
	{
		$font = ['common' => [], 'pages' => [], 'chars' => [], 'kernings' => []];

		foreach(preg_split('/\r\n|\r|\n/', $bytes) ?: [] as $line)
		{
			if(!preg_match('/^\s*(\w+)(.*)$/', $line, $match))
			{
				continue;
			}

			preg_match_all('/(\w+)=("([^"]*)"|\S*)/', $match[2], $pairs, PREG_SET_ORDER);
			$fields = [];

			foreach($pairs as $pair)
			{
				$fields[$pair[1]] = isset($pair[3]) && $pair[2] !== '' && $pair[2][0] === '"' ? $pair[3] : $pair[2];
			}

			self::section($font, $match[1], $fields);
		}

		return $font;
	}

	/**
	 * Read the XML form: info, common, page, char and kerning elements with their fields as attributes.
	 *
	 * @param string $bytes The file's contents.
	 * @return array<string,mixed> Sections as parse() returns them, before validation.
	 */
	private static function xml(string $bytes): array
	{
		$font = ['common' => [], 'pages' => [], 'chars' => [], 'kernings' => []];
		$bytes = preg_replace('/<!--.*?-->/s', '', $bytes) ?? '';
		preg_match_all('/<(info|common|page|char|kerning)\b([^>]*)>/', $bytes, $elements, PREG_SET_ORDER);

		foreach($elements as $element)
		{
			preg_match_all('/(\w+)\s*=\s*("([^"]*)"|\'([^\']*)\')/', $element[2], $pairs, PREG_SET_ORDER);
			$fields = [];

			foreach($pairs as $pair)
			{
				$value = isset($pair[4]) ? $pair[4] : $pair[3];
				$fields[$pair[1]] = html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
			}

			self::section($font, $element[1], $fields);
		}

		return $font;
	}

	/**
	 * Read the JSON form, whose pages are a list of file names and whose chars and kernings are lists of records.
	 *
	 * @param string $bytes The file's contents.
	 * @return array<string,mixed> Sections as parse() returns them, before validation.
	 */
	private static function json(string $bytes): array
	{
		$data = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);

		if(!is_array($data) || !is_array($data['common'] ?? null) || !is_array($data['chars'] ?? null))
		{
			throw new \InvalidArgumentException('A JSON BMFont needs common and chars sections');
		}

		$font = ['common' => [], 'pages' => [], 'chars' => [], 'kernings' => []];
		self::section($font, 'common', $data['common']);

		foreach(array_values($data['pages'] ?? []) as $id => $page)
		{
			self::section($font, 'page', is_array($page) ? $page : ['id' => $id, 'file' => $page]);
		}

		foreach($data['chars'] as $char)
		{
			self::section($font, 'char', is_array($char) ? $char : []);
		}

		foreach($data['kernings'] ?? [] as $pair)
		{
			self::section($font, 'kerning', is_array($pair) ? $pair : []);
		}

		return $font;
	}

	/**
	 * Read the binary form, version 3: numbered blocks for info, common, pages, chars and kerning pairs.
	 *
	 * @param string $bytes The file's contents.
	 * @return array<string,mixed> Sections as parse() returns them, before validation.
	 */
	private static function binary(string $bytes): array
	{
		if(strlen($bytes) < 4 || ord($bytes[3]) !== 3)
		{
			throw new \InvalidArgumentException('Only version 3 of the binary BMFont form is supported');
		}

		$font = ['common' => [], 'pages' => [], 'chars' => [], 'kernings' => []];
		$at = 4;

		while($at < strlen($bytes))
		{
			if($at + 5 > strlen($bytes))
			{
				throw new \InvalidArgumentException('A binary BMFont block header is cut short');
			}

			$type = ord($bytes[$at]);
			$size = unpack('V', $bytes, $at + 1)[1];
			$block = substr($bytes, $at + 5, $size);
			$at += 5 + $size;

			if(strlen($block) !== $size)
			{
				throw new \InvalidArgumentException('A binary BMFont block is cut short');
			}

			match($type)
			{
				1 => null,
				2 => self::binaryCommon($font, $block),
				3 => self::binaryPages($font, $block),
				4 => self::binaryRecords($font, 'char', $block, 20),
				5 => self::binaryRecords($font, 'kerning', $block, 10),
				default => throw new \InvalidArgumentException("Unknown binary BMFont block $type"),
			};
		}

		return $font;
	}

	/**
	 * Read the binary common block.
	 *
	 * @param array<string,mixed> $font Sections read so far, given the common section.
	 * @param string $block The block's bytes.
	 * @return void Records the line metrics, page size and whether channels are packed.
	 */
	private static function binaryCommon(array &$font, string $block): void
	{
		if(strlen($block) < 15)
		{
			throw new \InvalidArgumentException('The binary BMFont common block is too short');
		}

		$c = unpack('vlineHeight/vbase/vscaleW/vscaleH/vpages/Cbits', $block);

		self::section($font, 'common', [
			'lineHeight' => $c['lineHeight']
			, 'base' => $c['base']
			, 'scaleW' => $c['scaleW']
			, 'scaleH' => $c['scaleH']
			, 'pages' => $c['pages']
			, 'packed' => ($c['bits'] & 0x80) ? 1 : 0
		]);
	}

	/**
	 * Read the binary pages block: one null-terminated file name for each page.
	 *
	 * @param array<string,mixed> $font Sections read so far, given the page files.
	 * @param string $block The block's bytes.
	 * @return void Records the files in page order.
	 */
	private static function binaryPages(array &$font, string $block): void
	{
		foreach(explode("\0", rtrim($block, "\0")) as $id => $file)
		{
			self::section($font, 'page', ['id' => $id, 'file' => $file]);
		}
	}

	/**
	 * Read fixed-size binary records: 20-byte characters or 10-byte kerning pairs.
	 *
	 * @param array<string,mixed> $font Sections read so far, given the records.
	 * @param string $kind 'char' or 'kerning'.
	 * @param string $block The block's bytes.
	 * @param int $size Bytes a record.
	 * @return void Records each one, with offsets and amounts read as signed numbers.
	 */
	private static function binaryRecords(array &$font, string $kind, string $block, int $size): void
	{
		if(strlen($block) % $size !== 0)
		{
			throw new \InvalidArgumentException("The binary BMFont $kind block has a partial record");
		}

		/**
		 * Read a 16-bit field as signed.
		 *
		 * @param int $value The field read as unsigned.
		 * @return int The same bits as a two's-complement number.
		 */
		$signed = static fn(int $value): int => $value >= 0x8000 ? $value - 0x10000 : $value;

		for($at = 0; $at < strlen($block); $at += $size)
		{
			if($kind === 'char')
			{
				$r = array_values(unpack('V1a/v4b/v3c/C2d', $block, $at));
				$fields = array_combine(self::CHAR, $r);

				foreach(['xoffset', 'yoffset', 'xadvance'] as $name)
				{
					$fields[$name] = $signed($fields[$name]);
				}
			}
			else
			{
				$r = unpack('Vfirst/Vsecond/vamount', $block, $at);
				$fields = ['first' => $r['first'], 'second' => $r['second'], 'amount' => $signed($r['amount'])];
			}

			self::section($font, $kind, $fields);
		}
	}

	/**
	 * Add one tagged record to the sections.
	 *
	 * @param array<string,mixed> $font Sections read so far, given the record.
	 * @param string $tag info, common, page, char or kerning. Other tags, such as chars and kernings counts, are
	 * skipped.
	 * @param array<string,mixed> $fields The record's fields as read.
	 * @return void Keeps whole-number fields as integers and page files as strings.
	 */
	private static function section(array &$font, string $tag, array $fields): void
	{

		/**
		 * Read a whole-number field.
		 *
		 * @param mixed $value The field as read: an integer, a whole float or a string of digits.
		 * @param string $name The field's name, for the error.
		 * @return int The number; anything else raises InvalidArgumentException.
		 */
		$number = static function(mixed $value, string $name): int {
			if(is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', trim($value))))
			{
				return (int)$value;
			}

			if(is_float($value) && floor($value) === $value)
			{
				return (int)$value;
			}

			throw new \InvalidArgumentException("BMFont field $name must be a whole number");
		};

		switch($tag)
		{
			case 'common':
				foreach(['lineHeight', 'base', 'scaleW', 'scaleH', 'pages', 'packed'] as $name)
				if(isset($fields[$name]))
				{
					$font['common'][$name] = $number($fields[$name], $name);
				}

				break;

			case 'page':
				$id = $number($fields['id'] ?? count($font['pages']), 'page id');

				$font['pages'][$id] = (string)($fields['file'] ?? throw new \InvalidArgumentException(
					'A page needs a file'
				));

				break;

			case 'char':
				$char = [];

				foreach(self::CHAR as $name)
				{
					$char[$name] = $number($fields[$name] ?? ($name === 'chnl' ? 15 : 0), $name);
				}

				$font['chars'][] = $char;
				break;

			case 'kerning':
				$font['kernings'][] = [
					'first' => $number($fields['first'] ?? -1, 'first')
					, 'second' => $number($fields['second'] ?? -1, 'second')
					, 'amount' => $number($fields['amount'] ?? 0, 'amount')
				];

				break;
		}
	}

	/**
	 * Check a read font before it is used.
	 *
	 * @param array<string,mixed> $font Sections as read.
	 * @return array<string,mixed> The same sections, with a positive line height, pages for every character, no
	 * packed channels and no repeated characters.
	 */
	private static function validate(array $font): array
	{
		if(($font['common']['lineHeight'] ?? 0) <= 0 || !isset($font['common']['base']))
		{
			throw new \InvalidArgumentException('A BMFont needs a positive lineHeight and a base');
		}

		if(!empty($font['common']['packed']))
		{
			throw new \InvalidArgumentException(
				'BMFonts with glyphs packed into separate color channels are not supported'
			);
		}

		$seen = [];

		foreach($font['chars'] as $char)
		{
			if($char['id'] < 0 || $char['id'] > 0x10FFFF || ($char['id'] >= 0xD800 && $char['id'] <= 0xDFFF))
			{
				throw new \InvalidArgumentException('BMFont character ' . $char['id'] . ' is not a Unicode codepoint');
			}

			if(isset($seen[$char['id']]))
			{
				throw new \InvalidArgumentException('BMFont character ' . $char['id'] . ' appears twice');
			}

			$seen[$char['id']] = true;

			if($char['width'] < 0 || $char['height'] < 0 || $char['x'] < 0 || $char['y'] < 0)
			{
				throw new \InvalidArgumentException(
					'BMFont character ' . $char['id'] . ' has a negative place or size'
				);
			}

			if($char['width'] > 0 && $char['height'] > 0 && !isset($font['pages'][$char['page']]))
			{
				throw new \InvalidArgumentException('BMFont character ' . $char['id'] . ' is on a missing page');
			}

			if($char['chnl'] !== 15 && $char['chnl'] !== 0)
			{
				throw new \InvalidArgumentException('BMFont glyphs in a single color channel are not supported');
			}
		}

		return $font;
	}

	/**
	 * Encode a codepoint as UTF-8 without the mbstring extension.
	 *
	 * @param int $codepoint A Unicode scalar value.
	 * @return string Its UTF-8 bytes.
	 */
	public static function utf8(int $codepoint): string
	{
		return match(true)
		{
			$codepoint < 0x80 => chr($codepoint),
			$codepoint < 0x800 => chr(0xC0 | $codepoint >> 6) . chr(0x80 | $codepoint & 0x3F),
			$codepoint < 0x10000 => chr(0xE0 | $codepoint >> 12) . chr(0x80 | $codepoint >> 6 & 0x3F)
				. chr(0x80 | $codepoint & 0x3F),
			default => chr(0xF0 | $codepoint >> 18) . chr(0x80 | $codepoint >> 12 & 0x3F)
				. chr(0x80 | $codepoint >> 6 & 0x3F) . chr(0x80 | $codepoint & 0x3F),
		};
	}
}
