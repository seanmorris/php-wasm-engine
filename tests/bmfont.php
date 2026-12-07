<?php
declare(strict_types=1);

use Phonics\Asset\Assets;
use Phonics\Render\BitmapFont;
use Phonics\Render\BMFont;
use Phonics\Tiled\Loader;

/**
 * One small BMFont, described once: a 20-pixel line, capitals 10 pixels tall from 4 below the top, and a kerned pair.
 *
 * @return array{common:array<string,int>,pages:array<int,string>,chars:list<array<string,int>>,kernings:list<array>}
 * The font as BMFont::parse() reads it.
 */
function bmfontModel(): array
{

	$char = static fn(int $id, int $x, int $w, int $h, int $xo, int $yo, int $adv, int $page = 0): array => [
		'id' => $id
		, 'x' => $x
		, 'y' => 2
		, 'width' => $w
		, 'height' => $h
		, 'xoffset' => $xo
		, 'yoffset' => $yo
		, 'xadvance' => $adv
		, 'page' => $page
		, 'chnl' => 15
	];

	return [
		'common' => ['lineHeight' => 20, 'base' => 14, 'scaleW' => 64, 'scaleH' => 32, 'pages' => 2, 'packed' => 0]
		, 'pages' => [0 => 'glyphs_0.png', 1 => 'glyphs_1.png']
		, 'chars' => [
			$char(32, 0, 0, 0, 0, 0, 5)
			, $char(65, 2, 9, 10, 0, 4, 10)
			, $char(86, 14, 9, 10, -1, 4, 9)
			, $char(72, 26, 8, 10, 1, 4, 10, 1)
			, $char(63, 36, 6, 10, 0, 4, 7)
			, $char(0x2665, 44, 9, 9, 0, 5, 11, 1)
		]
		, 'kernings' => [['first' => 65, 'second' => 86, 'amount' => -2]]
	];
}

/**
 * Write a font in the text form.
 *
 * @param array<string,mixed> $font The font as bmfontModel() describes it.
 * @return string The text form, with an info line and counts as BMFont writes them.
 */
function bmfontText(array $font): string
{

	$pairs = static fn(array $fields): string => implode(
		' '
		, array_map(static fn(string $key, mixed $value): string => "$key=$value", array_keys($fields), $fields)
	);

	$lines = ['info face="Test Face" size=16 bold=0 italic=0 charset="" unicode=1 padding=0,0,0,0 spacing=1,1'];
	$lines[] = 'common ' . $pairs($font['common']);

	foreach($font['pages'] as $id => $file)
	{
		$lines[] = "page id=$id file=\"$file\"";
	}

	$lines[] = 'chars count=' . count($font['chars']);

	foreach($font['chars'] as $char)
	{
		$lines[] = 'char ' . $pairs($char);
	}

	$lines[] = 'kernings count=' . count($font['kernings']);

	foreach($font['kernings'] as $pair)
	{
		$lines[] = 'kerning ' . $pairs($pair);
	}

	return implode("\r\n", $lines) . "\r\n";
}

/**
 * Write a font in the XML form.
 *
 * @param array<string,mixed> $font The font as bmfontModel() describes it.
 * @return string The XML form, with a declaration, a comment and attributes in double quotes.
 */
function bmfontXml(array $font): string
{

	$attributes = static fn(array $fields): string => implode(
		' '
		, array_map(
			static fn(string $key, mixed $value): string => $key . '="' . htmlspecialchars((string)$value) . '"'
			, array_keys($fields)
			, $fields
		)
	);

	$xml = "<?xml version=\"1.0\"?>\n<!-- written by a test -->\n<font>\n"
		. "  <info face=\"Test &amp; Face\" size=\"16\"/>\n  <common " . $attributes(
			$font['common']
		) . "/>\n  <pages>\n";

	foreach($font['pages'] as $id => $file)
	{
		$xml .= "    <page id=\"$id\" file=\"$file\" />\n";
	}

	$xml .= "  </pages>\n  <chars count=\"" . count($font['chars']) . "\">\n";

	foreach($font['chars'] as $char)
	{
		$xml .= '    <char ' . $attributes($char) . "/>\n";
	}

	$xml .= "  </chars>\n  <kernings>\n";

	foreach($font['kernings'] as $pair)
	{
		$xml .= '    <kerning ' . $attributes($pair) . "/>\n";
	}

	return $xml . "  </kernings>\n</font>\n";
}

/**
 * Write a font in the binary form, version 3.
 *
 * @param array<string,mixed> $font The font as bmfontModel() describes it.
 * @return string The binary form with all five blocks.
 */
function bmfontBinary(array $font): string
{

	$block = static fn(int $type, string $bytes): string => chr($type) . pack('V', strlen($bytes)) . $bytes;
	$c = $font['common'];
	$info = pack('vCCvCCCCCCCC', 16, 0, 0, 100, 1, 0, 0, 0, 0, 1, 1, 0) . "Test Face\0";
	$common = pack('vvvvvCCCCC', $c['lineHeight'], $c['base'], $c['scaleW'], $c['scaleH'], $c['pages'], 0, 0, 0, 0, 0);
	$pages = implode('', array_map(static fn(string $file): string => "$file\0", $font['pages']));
	$chars = $kernings = '';

	foreach($font['chars'] as $r)
	{
		$chars .= pack(
			'VvvvvvvvCC'
			, $r['id']
			, $r['x']
			, $r['y']
			, $r['width']
			, $r['height']
			, $r['xoffset'] & 0xFFFF
			, $r['yoffset'] & 0xFFFF
			, $r['xadvance'] & 0xFFFF
			, $r['page']
			, $r['chnl']
		);
	}

	foreach($font['kernings'] as $pair)
	{
		$kernings .= pack('VVv', $pair['first'], $pair['second'], $pair['amount'] & 0xFFFF);
	}

	return "BMF\3" . $block(1, $info) . $block(2, $common) . $block(3, $pages) . $block(4, $chars)
		. $block(5, $kernings);
}

/**
 * A loader that reads raw bytes from a table of files.
 *
 * @param array<string,string> $files File contents by path.
 * @return Loader A loader whose assets come from the table.
 */
function bmfontFiles(array $files): Loader
{
	return new Loader(new Assets(static fn(string $path): string|false => $files[$path] ?? false));
}

test('BMFont reads the same font from its text, XML, JSON and binary forms', function() {
	$model = bmfontModel();

	$json = json_encode([
		'pages' => array_values($model['pages'])
		, 'info' => ['face' => 'Test Face', 'size' => 16]
		, 'common' => $model['common']
		, 'chars' => $model['chars']
		, 'kernings' => $model['kernings']
	]);

	$forms = [
		'text' => bmfontText($model)
		, 'xml' => bmfontXml($model)
		, 'json' => $json
		, 'json with BOM' => "\xEF\xBB\xBF" . $json
		, 'binary' => bmfontBinary($model)
	];

	foreach($forms as $name => $bytes)
	{
		check(BMFont::recognizes($bytes), "$name is recognized");
		$read = BMFont::parse($bytes);

		check(
			$read['pages'] === $model['pages'] && $read['chars'] === $model['chars'] && $read['kernings'] === $model[
				'kernings'
			] && $read['common']['lineHeight'] === 20 && $read['common']['base'] === 14
			, "$name reads the whole font"
		);
	}

	check(BMFont::recognizes("\xEF\xBB\xBF" . $forms['text']), 'A byte-order mark does not hide the text form');

	check(
		!BMFont::recognizes(file_get_contents(dirname(__DIR__) . '/examples/assets/font.tsj'))
		, 'A Tiled font is not a BMFont'
	);

	check(BMFont::utf8(0x2665) === '♥' && BMFont::utf8(0x1F600) === "\u{1F600}" && BMFont::utf8(0xE9) === 'é');
});

test('BMFont rejects packed channels, repeated or misplaced characters and damaged binary files', function() {
	$model = bmfontModel();
	$packed = $model;
	$packed['common']['packed'] = 1;
	$repeated = $model;
	$repeated['chars'][] = $model['chars'][1];
	$lost = $model;
	$lost['chars'][1]['page'] = 4;
	$channel = $model;
	$channel['chars'][1]['chnl'] = 4;
	$flat = $model;
	$flat['common']['lineHeight'] = 0;

	foreach([$packed, $repeated, $lost, $channel, $flat] as $bad)
	{
		rejects(fn() => BMFont::parse(bmfontText($bad)));
	}

	$binary = bmfontBinary($model);
	rejects(fn() => BMFont::parse(substr($binary, 0, -3)));
	rejects(fn() => BMFont::parse("BMF\2" . substr($binary, 4)));
	rejects(fn() => BMFont::parse("BMF\3" . chr(9) . pack('V', 0)));
	rejects(fn() => BMFont::parse(str_replace('x=2 ', 'x=two ', bmfontText($model))));
});

test('A BMFont lays out like a Tiled font: its offsets, advances, kerning and page tiles', function() {
	$font = new BitmapFont(bmfontFiles(['fonts/test.fnt' => bmfontText(bmfontModel())]), 'fonts/test.fnt');
	near($font->lineHeight, 20);
	near($font->spaceAdvance, 5);

	$layout = $font->layout('A V', 2);
	[$a, $v] = $layout['sprites'];
	near($a->x, 0);
	near($a->y, 8);
	near($v->x, 2 * (10 + 5 - 1));
	near($layout['width'], 2 * (10 + 5 + 9));
	check($a->crop === [0, 0, 9, 10] && !$a->smooth && $a->scaleX === 2.0);

	// The kerned pair closes up by two source pixels, in layout, measure and width alike.
	$kerned = $font->layout('AV');
	near($kerned['sprites'][1]->x, 10 - 2 - 1);
	near($kerned['width'], 10 - 2 + 9);
	near($font->measure('AV')['width'], 17);
	near($font->width('AV', 3), 51);
	near($font->width('A V'), 24);

	// Wrapping between the pair drops the kerning: the second line starts at its own offset.
	$wrapped = $font->layout('AV', 1, 12);
	near($wrapped['sprites'][1]->x, -1);
	near($wrapped['sprites'][1]->y, 4 + 20);

	// Each glyph is a tile on its own page, read relative to the description.
	$tiles = [];

	foreach($font->map->tilesets as $set)
	{
		foreach($set['definitions'] as $local => $tile)
		{
			$tiles[$set['firstgid'] + $local] = $tile;
		}
	}

	$h = $font->layout('H')['sprites'][0];
	check($tiles[$a->gid]['rect'] === [2, 2, 9, 10] && $tiles[$a->gid]['image'] === 'fonts/glyphs_0.png');
	check($tiles[$h->gid]['rect'] === [26, 2, 8, 10] && $tiles[$h->gid]['image'] === 'fonts/glyphs_1.png');
	check(count($tiles) === 5, 'The space has no tile');
	check($font->layout('♥')['sprites'][0]->tint === [1, 1, 1, 1]);
});

test('capHeight scales a BMFont so its capitals span the Tiled fonts\' box from the top of the line', function() {
	$loader = bmfontFiles(['test.fnt' => bmfontText(bmfontModel())]);
	$font = new BitmapFont($loader, 'test.fnt', options: ['capHeight' => 12]);
	$ratio = 10 / 12;
	$h = $font->layout('H', 2)['sprites'][0];
	near($h->y, 0);
	near($h->x, 2 * 1 / $ratio);
	near($h->scaleX, 2 / $ratio);
	near($h->crop[3] * $h->scaleY, 24);
	check($h->smooth, 'A scaled BMFont filters smoothly');
	near($font->lineHeight, 20 / $ratio);
	near($font->width('AV'), 17 / $ratio);

	$dense = new BitmapFont($loader, 'test.fnt', options: ['pixelRatio' => 2, 'smooth' => false, 'tint' => false]);
	$glyph = $dense->layout('A', 1, tint: [1, 0, 0, .5])['sprites'][0];
	near($glyph->scaleX, .5);
	near($dense->lineHeight, 10);
	check(!$glyph->smooth && $glyph->tint === [1, 1, 1, .5]);

	rejects(fn() => new BitmapFont($loader, 'test.fnt', options: ['capHeight' => 12, 'pixelRatio' => 2]));
	rejects(fn() => new BitmapFont($loader, 'test.fnt', options: ['capHeight' => 0]));
	$noCapitals = bmfontModel();
	$noCapitals['chars'] = [$noCapitals['chars'][0], $noCapitals['chars'][1], $noCapitals['chars'][2]];

	rejects(fn() => new BitmapFont(bmfontFiles([
		'x.fnt' => bmfontText($noCapitals)
	]), 'x.fnt', options: [
		'capHeight' => 12
	]));

	$tiled = dirname(__DIR__) . '/examples/assets/font.tsj';
	rejects(fn() => new BitmapFont(new Loader, $tiled, options: ['capHeight' => 12]));
});

test('A BMFont folds case without lowercase letters, falls back, and borrows missing characters', function() {
	$model = bmfontModel();
	$font = new BitmapFont(bmfontFiles(['test.fnt' => bmfontText($model)]), 'test.fnt');

	check(
		$font->layout('a')['sprites'][0]->gid === $font->layout('A')['sprites'][0]->gid
		, 'Lowercase reads as capitals'
	);

	check(
		$font->layout('!')['sprites'][0]->gid === $font->layout('?')['sprites'][0]->gid
		, 'A missing character falls back'
	);

	$kept = new BitmapFont(bmfontFiles(['test.fnt' => bmfontText($model)]), 'test.fnt', options: ['caseFold' => false]);
	check($kept->layout('a')['sprites'][0]->gid === $kept->layout('?')['sprites'][0]->gid);

	// Without a question mark the font draws nothing for a missing character, a space wide.
	$model['chars'] = array_values(array_filter($model['chars'], static fn(array $c): bool => $c['id'] !== 63));
	$loader = bmfontFiles(['bare.fnt' => bmfontText($model)]);
	$bare = new BitmapFont($loader, 'bare.fnt');
	$gap = $bare->layout('A!A');
	check(count($gap['sprites']) === 2);
	near($gap['sprites'][1]->x, 10 + 5);
	rejects(fn() => new BitmapFont($loader, 'bare.fnt', options: ['fallback' => '!']));

	// A fill font supplies the characters the BMFont lacks and nothing it has.
	$tiled = dirname(__DIR__) . '/examples/assets/font.tsj';

	$filled = new BitmapFont(new Loader(
		new Assets(
			static fn(string $path): string|false => $path === 'bare.fnt'
				? bmfontText($model)
				: file_get_contents($path)
		)
	), 'bare.fnt', options: [
		'fill' => [$tiled]
	]);

	$tiledFont = new BitmapFont(new Loader, $tiled);
	$question = $filled->layout('?')['sprites'][0];

	check(
		$question->crop === $tiledFont->layout('?')['sprites'][0]->crop && !$question->smooth
		, 'The fill font draws ?'
	);

	$a = $filled->layout('A')['sprites'][0];
	check($a->crop === [0, 0, 9, 10], 'The BMFont keeps its own A');
});

test('A BMFont fill font scales by its own capitals and adds only missing characters', function() {
	$model = bmfontModel();
	// The same face drawn twice as large, with an exclamation mark the main font lacks.
	$large = $model;
	$large['common']['lineHeight'] = 40;
	$large['common']['base'] = 28;

	foreach($large['chars'] as &$char)
	{
		foreach(['width', 'height', 'xoffset', 'yoffset', 'xadvance'] as $field)
		{
			$char[$field] *= 2;
		}
	}

	unset($char);
	$large['chars'][] = [
		'id' => 33
		, 'x' => 50
		, 'y' => 2
		, 'width' => 4
		, 'height' => 20
		, 'xoffset' => 2
		, 'yoffset' => 8
		, 'xadvance' => 8
		, 'page' => 0
		, 'chnl' => 15
	];

	$large['kernings'] = [['first' => 65, 'second' => 33, 'amount' => -6]];
	$loader = bmfontFiles(['main.fnt' => bmfontText($model), 'large.fnt' => bmfontText($large)]);
	$font = new BitmapFont($loader, 'main.fnt', options: ['capHeight' => 12, 'fill' => ['large.fnt']]);
	$bang = $font->layout('!')['sprites'][0];
	near($bang->y, 0);
	near($bang->crop[3] * $bang->scaleY, 12);
	near($font->width('!'), 8 * 12 / 20);
	check($font->layout('A')['sprites'][0]->crop === [0, 0, 9, 10], 'The main font keeps its own A');
	near($font->width('A!'), 10 * 12 / 10 + 8 * 12 / 20);
	near($font->lineHeight, 20 * 12 / 10);
});

test('A BMFont fill font of symbols alone takes the font\'s own scale', function() {
	$model = bmfontModel();
	// A play symbol drawn to the main font's metrics, with no capitals to measure it by.
	$symbols = $model;
	$symbols['chars'] = [
		[
			'id' => 0x25B6
			, 'x' => 50
			, 'y' => 2
			, 'width' => 8
			, 'height' => 10
			, 'xoffset' => 1
			, 'yoffset' => array_column($model['chars'], 'yoffset', 'id')[65]
			, 'xadvance' => 10
			, 'page' => 0
			, 'chnl' => 15
		]
	];

	$symbols['kernings'] = [];
	$loader = bmfontFiles(['main.fnt' => bmfontText($model), 'symbols.fnt' => bmfontText($symbols)]);
	$font = new BitmapFont($loader, 'main.fnt', options: ['capHeight' => 12, 'fill' => ['symbols.fnt']]);
	$play = $font->layout('▶')['sprites'][0];
	$capital = $font->layout('A')['sprites'][0];
	near($play->scaleY, $capital->scaleY);
	near($play->y, $capital->y);
	near($font->width('▶'), $font->width('A'));
	rejects(fn() => new BitmapFont($loader, 'symbols.fnt', options: ['capHeight' => 12]));
});
