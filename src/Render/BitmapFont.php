<?php
declare(strict_types=1);
namespace Phonics\Render;

use Phonics\Asset\Assets;
use Phonics\Tiled\Loader;
use Phonics\Tiled\TileMap;

/**
 * A font assembled from annotated Tiled tilesets or an AngelCode BMFont, independent of GPU allocation.
 *
 * Glyph metrics, aliases, fallback behavior, kerning and themed symbol sheets are resolved before renderers allocate
 * atlas or GPU resources. A BMFont's characters become tiles on its page images, so every renderer that draws a Tiled
 * font draws a BMFont the same way.
 */
final class BitmapFont
{
	/** Options that only a BMFont source takes. */
	private const BMFONT_OPTIONS = ['capHeight', 'pixelRatio', 'smooth', 'tint'];
	/** Synthetic map containing every glyph and symbol tileset used by the font atlas. */
	public TileMap $map;
	/** Baseline-to-baseline distance in logical font pixels. */
	public float $lineHeight;
	/** Logical advance assigned to a space character. */
	public float $spaceAdvance;
	/** Preferred symbol theme used before generic glyph fallback. */
	public string $theme = 'generic';
	/** Glyph metrics indexed by Unicode codepoint. */
	private array $glyphs = [];
	/** Logical kerning between two characters, keyed by the pair joined with a NUL byte. */
	private array $kerning = [];
	/** The BMFont's capital top and source pixels to a logical pixel, for a symbol-only fill font to share. */
	private ?array $bmScale = null;
	/** Fallback glyph used when a requested codepoint is absent. */
	private string $fallback;
	/** Glyph drawn for a missing character when the font has no fallback character: nothing, a space wide. */
	private ?array $blank = null;
	/** Whether glyph lookup folds lowercase text to uppercase. */
	private bool $caseFold;
	/** Local tile ID that the next tileset's glyphs start after. */
	private int $first = 1;

	/**
	 * Read font metrics and glyphs from a Tiled tileset or a BMFont, optionally adding themed symbol sheets.
	 *
	 * @param Loader $loader Shared Tiled and asset loader.
	 * @param string $path Font TSJ with font.* and glyph.* custom properties, or a BMFont description in its text,
	 * XML, JSON or binary form.
	 * @param list<string> $symbols Additional annotated TSJ paths sharing this font atlas.
	 * @param array<string,mixed> $options For a BMFont: capHeight scales and places the font so its capitals span that
	 * many logical pixels from the top of the line, as the Tiled fonts' do; otherwise pixelRatio sets the source
	 * pixels to a logical pixel (1 by default). smooth filters the glyphs linearly (by default when scaled) and tint
	 * lets text colors multiply them (true by default). For any font: fallback names the character drawn for a missing
	 * one, caseFold looks up lowercase text in uppercase, and fill lists annotated TSJ fonts whose glyphs stand in for
	 * characters this font and its symbols lack.
	 * @return void Indexes characters by metadata, never by their position in the sheet.
	 */
	public function __construct(Loader $loader, string $path, array $symbols = [], array $options = [])
	{
		$this->map = new TileMap($path, ['tilewidth' => 1, 'tileheight' => 1]);
		$bytes = $loader->assets->read($path);

		if(BMFont::recognizes($bytes))
		{
			$this->readBMFont(BMFont::parse($bytes), $path, $options);
		}
		else
		{
			if($extra = array_intersect(self::BMFONT_OPTIONS, array_keys($options)))
			{
				throw new \InvalidArgumentException(implode(', ', $extra) . ' only apply to a BMFont');
			}

			$data = $loader->assets->json($path);
			$properties = Loader::properties($data['properties'] ?? []);
			$this->lineHeight = self::positive($properties['font.lineHeight'] ?? $data['tileheight']);
			$this->spaceAdvance = self::positive($properties['font.spaceAdvance'] ?? $data['tilewidth']);
			$this->fallback = $options['fallback'] ?? $properties['font.fallback'] ?? '?';
			$this->caseFold = $options['caseFold'] ?? $properties['font.caseFold'] ?? false;
			$this->addTiles($loader->tileset($path), false);
		}

		foreach($symbols as $source)
		{
			$this->addTiles($loader->tileset($source), false);
		}

		foreach($options['fill'] ?? [] as $source)
		{
			$fill = $loader->assets->read($source);

			if(BMFont::recognizes($fill))
			{
				$this->readBMFont(BMFont::parse($fill), $source, $options, true);
			}
			else
			{
				$this->addTiles($loader->tileset($source), true);
			}
		}

		if(!isset($this->glyphs[''][$this->fallback]))
		{
			if($this->blank === null)
			{
				throw new \InvalidArgumentException('The font must annotate its fallback glyph');
			}

			if(isset($options['fallback']))
			{
				throw new \InvalidArgumentException("The font has no {$options['fallback']} for its fallback");
			}
		}
	}

	/**
	 * Index the glyphs of one annotated Tiled tileset.
	 *
	 * @param array<int,array<string,mixed>> $tiles Tile definitions from Loader::tileset().
	 * @param bool $fill Whether the tileset only stands in for characters the font lacks. Otherwise a character
	 * defined twice for one theme is an error.
	 * @return void Adds the tileset to the font's map and its glyphs to the index.
	 */
	private function addTiles(array $tiles, bool $fill): void
	{
		$first = $this->first;
		$this->map->tilesets[] = ['firstgid' => $first, 'definitions' => $tiles];

		foreach($tiles as $id => $tile)
		{
			$p = $tile['properties'];

			if(!isset($p['glyph.char']))
			{
				continue;
			}

			foreach(['glyph.offsetX', 'glyph.offsetY'] as $metric)
			{
				if(isset($p[$metric]) && (!is_numeric($p[$metric]) || !is_finite((float)$p[$metric])))
				{
					throw new \InvalidArgumentException('Glyph offsets must be finite numbers');
				}
			}

			$chars = self::characters($p['glyph.char']);

			if(count($chars) !== 1)
			{
				throw new \InvalidArgumentException('glyph.char must contain one Unicode character');
			}

			$width = (int)($p['glyph.width'] ?? $tile['rect'][2]);
			$height = (int)($p['glyph.height'] ?? $tile['rect'][3]);
			$crop = [
				(int)($p['glyph.cropX'] ?? 0)
				, (int)($p['glyph.cropY'] ?? 0)
				, $width
				, $height
			];

			$probe = new Sprite($first + $id);
			$probe->crop = $crop;
			$probe->rectangle($tile['rect']);
			$pixelRatio = self::positive($p['glyph.pixelRatio'] ?? 1);
			$glyph = [
				'gid' => $first + $id
				, 'crop' => $crop
				, 'advance' => self::positive($p['glyph.advance'] ?? $width / $pixelRatio)
				, 'x' => (float)($p['glyph.offsetX'] ?? 0)
				, 'y' => (float)($p['glyph.offsetY'] ?? 0)
				, 'tint' => (bool)($p['glyph.tint'] ?? true)
				, 'pixelRatio' => $pixelRatio
				, 'smooth' => (bool)($p['glyph.smooth'] ?? false)
				, 'empty' => false
			];

			$theme = $p['glyph.theme'] ?? '';

			foreach(array_merge($chars, self::characters($p['glyph.aliases'] ?? '')) as $char)
			{
				if(isset($this->glyphs[$theme][$char]))
				{
					if($fill)
					{
						continue;
					}

					throw new \InvalidArgumentException("Duplicate glyph $char for theme $theme");
				}

				$this->glyphs[$theme][$char] = $glyph;
			}
		}

		$this->first += $tiles ? max(array_keys($tiles)) + 1 : 0;
	}

	/**
	 * Index a BMFont's characters as tiles on its page images.
	 *
	 * @param array<string,mixed> $font The font as BMFont::parse() reads it.
	 * @param string $path The description's path, which page files are relative to.
	 * @param array<string,mixed> $options The constructor's options. A fill font is scaled by the same capHeight or
	 * pixelRatio, measured by its own capitals; a fill font with no capitals, of symbols alone, takes the BMFont's
	 * scale and capital top, so it must be drawn to the same line metrics.
	 * @param bool $fill Whether the font only stands in for characters the font lacks.
	 * @return void Sets the line metrics, fallback and case folding, and adds the glyphs and kerning. A fill font adds
	 * only the glyphs for characters the font has none for.
	 */
	private function readBMFont(array $font, string $path, array $options, bool $fill = false): void
	{
		$chars = [];

		foreach($font['chars'] as $char)
		{
			$chars[BMFont::utf8($char['id'])] = $char;
		}

		$capTop = 0;
		$ratio = self::positive($options['pixelRatio'] ?? 1);

		if(isset($options['capHeight']))
		{
			if(isset($options['pixelRatio']))
			{
				throw new \InvalidArgumentException('Give a BMFont either capHeight or pixelRatio');
			}

			// The capitals' top and height come from the first flat-topped capital the font has. A fill font of symbols
			// alone, drawn to the font's own line metrics, takes the font's.
			$capital = $chars['H'] ?? $chars['I'] ?? $chars['E'] ?? $chars['T'] ?? $chars['X'] ?? null;

			if($capital === null && $fill && $this->bmScale !== null)
			{
				[$capTop, $ratio] = $this->bmScale;
			}
			elseif($capital === null)
			{
				throw new \InvalidArgumentException('capHeight needs a font with H, I, E, T or X');
			}
			else
			{
				$capTop = $capital['yoffset'];
				$ratio = self::positive($font['common']['base'] - $capTop) / self::positive($options['capHeight']);
			}
		}

		if(!$fill)
		{
			$this->bmScale = [$capTop, $ratio];
		}

		$smooth = (bool)($options['smooth'] ?? $ratio !== 1.0);
		$tint = (bool)($options['tint'] ?? true);
		$tiles = [];

		foreach($chars as $text => $char)
		{
			if($fill && isset($this->glyphs[''][$text]))
			{
				continue;
			}

			$glyph = [
				'gid' => 0
				, 'crop' => [0, 0, $char['width'], $char['height']]
				, 'advance' => $char['xadvance'] / $ratio
				, 'x' => $char['xoffset'] / $ratio
				, 'y' => ($char['yoffset'] - $capTop) / $ratio
				, 'tint' => $tint
				, 'pixelRatio' => $ratio
				, 'smooth' => $smooth
				, 'empty' => $char['width'] === 0 || $char['height'] === 0
			];

			if(!$glyph['empty'])
			{
				$id = count($tiles);
				$glyph['gid'] = $this->first + $id;
				$tiles[$id] = [
					'id' => $id
					, 'firstgid' => 1
					, 'rect' => [$char['x'], $char['y'], $char['width'], $char['height']]
					, 'offset' => [0, 0]
					, 'image' => Assets::relative($path, $font['pages'][$char['page']])
					, 'sourceUrl' => $path
					, 'identity' => $path . '#' . $char['id']
					, 'propertyRecords' => []
					, 'properties' => []
				];
			}

			$this->glyphs[''][$text] = $glyph;
		}

		$this->map->tilesets[] = ['firstgid' => $this->first, 'definitions' => $tiles];
		$this->first += count($tiles);

		// Kerning pairs belong to one font, and a fill font's line metrics give way to the font's own.
		if($fill)
		{
			return;
		}

		$this->lineHeight = self::positive($font['common']['lineHeight'] / $ratio);
		$this->spaceAdvance = self::positive(($chars[' ']['xadvance'] ?? $font['common']['lineHeight'] / 4) / $ratio);
		$this->fallback = $options['fallback'] ?? '?';
		// A font drawn only in capitals reads lowercase text in them.
		$lower = array_intersect(array_keys($chars), range('a', 'z'));
		$this->caseFold = (bool)($options['caseFold'] ?? (!$lower && isset($chars['A'])));

		foreach($font['kernings'] as $pair)
		{
			if($pair['first'] >= 0 && $pair['second'] >= 0 && $pair['amount'] !== 0)
			{
				$this->kerning[BMFont::utf8($pair['first']) . "\0"
					. BMFont::utf8($pair['second'])
				] = $pair['amount'] / $ratio;
			}
		}

		if(!isset($chars[$this->fallback]))
		{
			$this->blank = [
				'gid' => 0
				, 'crop' => [0, 0, 1, 1]
				, 'advance' => $this->spaceAdvance
				, 'x' => 0.
				, 'y' => 0.
				, 'tint' => $tint
				, 'pixelRatio' => 1.
				, 'smooth' => false
				, 'empty' => true
			];
		}
	}

	/**
	 * Validate a positive finite pixel metric.
	 *
	 * @param mixed $value Numeric metric read from Tiled properties.
	 * @return float Validated advance, scale, or line height.
	 */
	private static function positive(mixed $value): float
	{
		if(!is_numeric($value) || !is_finite((float)$value) || $value <= 0)
		{
			throw new \InvalidArgumentException('Font metrics must be positive and finite');
		}

		return (float)$value;
	}

	/**
	 * Split UTF-8 into codepoints without requiring an optional PHP extension.
	 *
	 * @param string $text Valid UTF-8 text to split.
	 * @return list<string> Unicode codepoints; invalid UTF-8 raises InvalidArgumentException.
	 */
	public static function characters(string $text): array
	{
		$chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);

		if($chars === false)
		{
			throw new \InvalidArgumentException('Text must contain valid UTF-8');
		}

		return $chars;
	}

	/**
	 * Resolve a themed character, ASCII case alias, or fallback without changing the text.
	 *
	 * @param string $char One Unicode codepoint.
	 * @return array<string,mixed> Glyph image, advance, and placement metadata.
	 */
	public function glyph(string $char): array
	{
		$char = $this->caseFold && strlen($char) === 1 ? strtoupper($char) : $char;

		return $this->glyphs[$this->theme][$char] ?? $this->glyphs[''][$char]
			?? $this->glyphs['generic'][$char] ?? $this->glyphs[''][$this->fallback] ?? $this->blank;
	}

	/**
	 * Lay out text at the origin with bounded lines and metadata-derived spacing.
	 *
	 * @param string $text UTF-8 text; CRLF is normalized to a line break.
	 * @param float $scale Positive output scale per logical font pixel, independent of texture
	 * density.
	 * @param float $maxWidth Maximum line width in output pixels; infinity disables wrapping.
	 * @param array{float,float,float,float} $tint RGBA multiplier for tintable glyphs.
	 * @param string $align Horizontal alignment of each line: left, center, or right.
	 * @param float|null $alignWidth Positive finite alignment box width, independent of wrapping.
	 * Null uses maxWidth when finite, otherwise the widest measured line. Overflow stays left.
	 * @return array{sprites:list<Sprite>,width:float,height:float,positions:array} Glyph batch,
	 * measured content dimensions, and aligned codepoint positions including the final caret.
	 */
	public function layout(
		string $text
		, float $scale = 1
		, float $maxWidth = INF
		, array $tint = [1, 1, 1, 1]
		, string $align = 'left'
		, ?float $alignWidth = null
	): array {
		self::positive($scale);

		if(is_nan($maxWidth) || $maxWidth <= 0)
		{
			throw new \InvalidArgumentException('Text width must be positive');
		}

		$factor = match($align)
		{
			'left' => 0.0, 'center' => .5, 'right' => 1.0,
			default => throw new \InvalidArgumentException('Alignment must be left, center, or right')
		};

		if($alignWidth !== null)
		{
			self::positive($alignWidth);
		}

		$x = $y = 0.0;
		$sprites = $positions = $lines = [];
		$chars = self::characters(str_replace(["\r\n", "\r"], "\n", $text));

		$previous = null;

		foreach($chars as $char)
		{
			$glyph = $this->glyph($char);
			$advance = ($char === ' ' ? $this->spaceAdvance : $glyph['advance']) * $scale;
			// Kerning moves a character toward or away from the one before it on the same line.
			$kern = $previous === null ? 0. : ($this->kerning[$previous . "\0" . $char] ?? 0.) * $scale;

			if($char === "\n" || ($x > 0 && $x + $kern + $advance > $maxWidth))
			{
				if($char === "\n")
				{
					$positions[] = [$x, $y];
				}

				$lines[] = [$x, count($sprites), count($positions)];
				$x = 0;
				$y += $this->lineHeight * $scale;
				$kern = 0.;
			}

			if($char === "\n")
			{
				$previous = null;
				continue;
			}

			$x += $kern;
			$previous = $char;
			$positions[] = [$x, $y];

			if($char !== ' ' && !$glyph['empty'])
			{
				$sprite = new Sprite($glyph['gid'], $x + $glyph['x'] * $scale, $y + $glyph['y'] * $scale, 0, 0);
				$sprite->crop = $glyph['crop'];
				$sprite->scaleX = $sprite->scaleY = $scale / $glyph['pixelRatio'];
				$sprite->outline = $sprite->animated = false;
				$sprite->smooth = $glyph['smooth'];
				$sprite->tint = $glyph['tint'] ? $tint : [1, 1, 1, $tint[3]];
				$sprites[] = $sprite;
			}

			$x += $advance;
		}

		$positions[] = [$x, $y];
		$lines[] = [$x, count($sprites), count($positions)];
		$width = max(array_column($lines, 0));
		$alignWidth ??= is_finite($maxWidth) ? $maxWidth : $width;
		$spriteIndex = $positionIndex = 0;

		foreach($lines as [$lineWidth, $spriteEnd, $positionEnd])
		{
			$offset = max(0, $alignWidth - $lineWidth) * $factor;

			while($spriteIndex < $spriteEnd)
			{
				$sprites[$spriteIndex++]->x += $offset;
			}

			while($positionIndex < $positionEnd)
			{
				$positions[$positionIndex++][0] += $offset;
			}
		}

		return [
			'sprites' => $sprites
			, 'width' => $width
			, 'height' => $text === '' ? 0.0 : $y + $this->lineHeight * $scale
			, 'positions' => $positions
		];
	}

	/**
	 * Measure one line without wrapping or building sprites, as layout() advances through it.
	 *
	 * @param string $line UTF-8 text without line breaks.
	 * @param float $scale Positive output scale.
	 * @return float Width in output pixels, kerning included.
	 */
	public function width(string $line, float $scale = 1): float
	{
		$width = 0.0;
		$previous = null;

		foreach(self::characters($line) as $char)
		{
			$width += ($char === ' ' ? $this->spaceAdvance : $this->glyph($char)['advance'])
				+ ($previous === null ? 0. : $this->kerning[$previous . "\0" . $char] ?? 0.);

			$previous = $char;
		}

		return $width * $scale;
	}

	/**
	 * Measure the same line boxes used by sprite layout.
	 *
	 * @param string $text UTF-8 text to measure.
	 * @param float $scale Positive output scale.
	 * @param float $maxWidth Maximum output line width.
	 * @return array{width:float,height:float} Dimensions in output pixels.
	 */
	public function measure(string $text, float $scale = 1, float $maxWidth = INF): array
	{
		$layout = $this->layout($text, $scale, $maxWidth);

		return ['width' => $layout['width'], 'height' => $layout['height']];
	}
}
