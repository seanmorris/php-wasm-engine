<?php
declare(strict_types=1);

require dirname(__DIR__, 3) . '/autoload.php';

require dirname(__DIR__) . '/autoload.php';

use TerrainPhonics\GrassShells;
use TerrainPhonics\MaterialShader;
use TerrainPhonics\Recipe;
use TerrainPhonics\SurfaceLayers;
use TerrainPhonics\TerrainAppearance;

$checks = 0;

/**
 * Count a passing check or stop at the first failure.
 * @param bool $valid Whether the check passed.
 * @param string $message What the check establishes.
 * @return void Throws when the check fails.
 */
function grassCheck(bool $valid, string $message): void
{
	global $checks;

	if(!$valid) throw new RuntimeException($message);

	$checks++;
}

// Every style names a surface the sandbox can report, and its settings stay inside what the shaders expect.
$surfaces = array_merge(Recipe::PRESETS, array_keys(TerrainAppearance::USES));

foreach(array_keys(GrassShells::PRESETS) as $name)
{
	$style = GrassShells::style($name);

	grassCheck(in_array($name, $surfaces, true), "$name is a preset or a surface style");
	grassCheck($style['height'] > 0. && $style['height'] <= 1.5, "$name grows a blade of sensible height");
	grassCheck($style['density'] >= 1. && $style['density'] <= 24., "$name packs one to twenty-four blades a meter");

	// A blade much wider than its cell would be cut off at the cell's edge.
	grassCheck(
		$style['width'] > 0. && $style['width'] * $style['density'] <= .75
		, "$name keeps each blade inside its cell"
	);

	grassCheck($style['lean'] >= 0. && $style['lean'] <= 1., "$name leans no further than it is tall");
	grassCheck($style['root'] > .3 && $style['root'] < 1., "$name darkens the ground between its blades");

	// The blend can at most double the ground's light.
	grassCheck(
		count($style['tip']) === 3 && min($style['tip']) >= .8 && max($style['tip']) <= 1.6
		, "$name brightens its tips by a displayable amount"
	);

	grassCheck(
		$style['slope'][0] < $style['slope'][1] && $style['slope'][1] <= 1.
		, "$name thins before it ends on a slope"
	);

	grassCheck($style['above'][0] < $style['above'][1], "$name starts above the water before it is full");
	grassCheck($style['top'] === null || $style['top'][0] < $style['top'][1], "$name thins before its upper limit");

	// A preset is one choice of the settings, so it passes the same check as settings a player makes.
	grassCheck(GrassShells::check(GrassShells::PRESETS[$name]) === $style, "$name is a valid set of grass settings");
}

/**
 * Whether check() refuses a set of settings.
 * @param array $style Settings to check.
 * @return bool True when it throws.
 */
function grassRefused(array $style): bool
{
	try
	{
		GrassShells::check($style);
	}
	catch(InvalidArgumentException)
	{
		return true;
	}

	return false;
}

$prairie = GrassShells::style('rolling-prairie');
grassCheck(GrassShells::check($prairie) === $prairie, 'Checking complete settings returns them unchanged');

foreach([-.1, .96, '0.5'] as $cutoff)
{
	try
	{
		GrassShells::check(['cutoff' => $cutoff] + $prairie);
		$refused = false;
	} catch(\InvalidArgumentException)
	{
		$refused = true;
	}

	grassCheck($refused, 'A cutoff outside 0 to .95, or not a number, is refused: ' . var_export($cutoff, true));
}

grassCheck(GrassShells::check(['cutoff' => .7] + $prairie)['cutoff'] === .7, 'A cutoff in range is kept');

$coastRecipe = (new Recipe(Recipe::showcase('paamayim-nekudotayim')))->values();
$coastLook = new TerrainAppearance(TerrainAppearance::PRESET_DEFAULTS['paamayim-nekudotayim'] ?? []);
$redEarth = null;

foreach(SurfaceLayers::landscape($coastRecipe, $coastLook)->layers as $row)
if($row['id'] === 'red-earth') $redEarth = $row;

grassCheck(
	GrassShells::style('paamayim-nekudotayim')['cutoff'] === .6 && !$redEarth['grass'] && $redEarth['patternGrass']
	, 'Paamayim Nekudotayim keeps its grass off the red of the red earth and grows it full or not at all'
);

grassCheck(
	GrassShells::check(['height' => 1, 'density' => 10, 'tip' => [1, 1, 1]])
	=== [
		'height' => 1.
		, 'density' => 10.
		, 'tip' => [1., 1., 1.]
		, 'width' => .032
		, 'root' => .93
		, 'lean' => .45
		, 'slope' => [.06, .16]
		, 'above' => [.5, 2.]
		, 'top' => null
		, 'wind' => .08
		, 'cutoff' => 0.
	]
	, 'Left-out settings take the preset defaults, and whole numbers become floats'
);

foreach(GrassShells::RANGES as $key => [$low, $high])
{
	$value = in_array($key, ['tip'], true)
		? [$low, $low, $low]
		: (in_array($key, ['slope', 'above', 'top'], true)
			? [$low, $high]
			: $low
		);

	$under = in_array($key, ['tip'], true)
		? [$low - .01, $low, $low]
		: (in_array($key, ['slope', 'above', 'top'], true)
			? [$low - .01, $high]
			: $low - .01
		);

	$over = in_array($key, ['tip'], true)
		? [$high, $high, $high + .01]
		: (in_array($key, ['slope', 'above', 'top'], true)
			? [$low, $high + .01]
			: $high + .01
		);

	// Width is checked against density, so give it the fewest blades.
	$base = ['density' => 1.] + $prairie;

	grassCheck(!grassRefused([$key => $value] + $base), "The grass $key accepts the ends of its range");
	grassCheck(grassRefused([$key => $under] + $base), "The grass $key refuses a value below its range");
	grassCheck(grassRefused([$key => $over] + $base), "The grass $key refuses a value above its range");
}

foreach(['slope', 'above', 'top'] as $key)
{
	grassCheck(grassRefused([$key => [.5, .5]] + $prairie), "The grass $key must start below where it ends");
	grassCheck(grassRefused([$key => [.5]] + $prairie), "The grass $key is a pair");
}

grassCheck(GrassShells::check(['top' => null] + $prairie)['top'] === null, 'Grass can grow at any elevation');
grassCheck(grassRefused(['colour' => 1] + $prairie), 'An unknown setting is refused');
grassCheck(grassRefused(['bare' => ['sand']] + $prairie), 'Which layers grow grass is up to the layers');
grassCheck(grassRefused(array_diff_key($prairie, ['height' => 0])), 'Height is required');
grassCheck(grassRefused(['height' => '1'] + $prairie), 'A setting is a number, not text');
grassCheck(grassRefused(['height' => NAN] + $prairie), 'A setting is a finite number');
grassCheck(grassRefused(['tip' => [1, 1]] + $prairie), 'The tip has three colors');
grassCheck(grassRefused(['tip' => ['r' => 1, 'g' => 1, 'b' => 1]] + $prairie), 'The tip is a list');


grassCheck(
	!grassRefused([
		'width' => .03
		, 'density' => 24.
	] + $prairie
	) && grassRefused([
		'width' => .04
		, 'density' => 24.
	] + $prairie
	)
	, 'Blades wider than three quarters of their cell are refused'
);

grassCheck(GrassShells::style('canyon') === null && GrassShells::style('') === null, 'Bare surfaces grow nothing');

grassCheck(
	GrassShells::steps(0) === 0 && GrassShells::steps(1) > 0 && GrassShells::steps(2) > GrassShells::steps(1)
	&& GrassShells::steps(9) === 0
	, 'Quality steps from off upward, and an unknown level draws nothing'
);

// The radius is the room the finest grid leaves around the eye, up to the reach, and nothing when the room is small.
grassCheck(GrassShells::radius([-28., -28., 28., 28.], [0., 5., 0.]) === 28., 'A centered eye uses the whole grid');

grassCheck(
	GrassShells::radius([-28., -28., 28., 28.], [10., 5., -4.]) === 18.
	, 'An off-center eye uses the nearest edge'
);

grassCheck(
	GrassShells::radius([-200., -200., 200., 200.], [0., 5., 0.]) === 120.
	, 'A wide grid is capped at the reach'
);

grassCheck(GrassShells::radius([-28., -28., 28., 28.], [25., 5., 0.]) === 0., 'An eye near the edge draws nothing');
grassCheck(GrassShells::radius([-28., -28., 28., 28.], [40., 5., 0.]) === 0., 'An eye outside the grid draws nothing');

// Snow hides blades in place. Thinning by the spacing of the lattice moved every blade as the cover changed.
grassCheck(
	GrassShells::buried(0.) === 0. && GrassShells::buried(1.) === .9 && GrassShells::buried(4.) === .9
	&& GrassShells::buried(-1.) === 0.
	, 'Snow hides up to nine blades in ten'
);

grassCheck(GrassShells::buried(.25) < GrassShells::buried(.5), 'Deeper snow hides more blades');

$grassSource = (new ReflectionClass(GrassShells::class))->getReflectionConstant('FRAGMENT')->getValue();

grassCheck(str_contains($grassSource, 'uBuried'), 'The blade pass hides snowed-under blades by cell');

// Past the blades, grass is marked with dots, on bare ground and on snow.

// The dots are laid out once. Every block's dot is the dot of the smaller block it keeps, so the dots stay put as the
// blocks change size.
$dotTable = GrassShells::dotTable();
grassCheck(strlen($dotTable) === 4 * 64 * 64 * 16, 'The dot table holds 64 by 64 blocks for each of 16 sizes');

$dotAt = static fn(int $size, int $x, int $y): array => array_values(
	unpack('C4', substr($dotTable, 4 * ($size * 4096 + ($y & 63) * 64 + ($x & 63)), 4))
);

$dotDrift = 0.;

for($size = 1; $size < 16; $size++)
for($y = 0; $y < 64; $y += 5)
for($x = 0; $x < 64; $x += 5)
{
	[$px,$py,$tone,$quarter] = $dotAt($size, $x, $y);
	[$cx,$cy,$childTone] = $dotAt($size - 1, 2 * $x + ($quarter & 1), 2 * $y + ($quarter >> 1));

	$dotDrift = max(
		$dotDrift
		, abs(($px + .5) / 256 - (($quarter & 1) + ($cx + .5) / 256) / 2)
		, abs(($py + .5) / 256 - (($quarter >> 1) + ($cy + .5) / 256) / 2)
		, $tone === $childTone ? 0. : 1.
	);
}

grassCheck($dotDrift < .002, 'A block and the smaller block it keeps put the dot in the same place');

grassCheck(
	GrassShells::radius([-500, -500, 500, 500], [0, 0, 0]) === 120.
		&& GrassShells::radius([-2000, -2000, 2000, 2000], [0, 0, 0], 1200.) === 1200.
		&& GrassShells::radius([-500, -500, 500, 500], [300, 0, 0], 1200.) === 200.
	, 'The dots reach as far as the grid leaves room, past the blades'
);

grassCheck(
	str_contains($grassSource, 'dressedAt(vWorld.xz + run)') && str_contains($grassSource, 'texelFetch(uInk')
	, 'The pass reads the paint under the ground each pixel shows'
);

grassCheck(
	!str_contains($grassSource, 'vRoad.x/vRoad.w') && str_contains($grassSource, 'dot(abs(vArms')
	, 'Road arms that meet keep their own distances'
);

$grassVertex = (new ReflectionClass(GrassShells::class))->getReflectionConstant('VERTEX')->getValue();

grassCheck(
	str_contains($grassSource, 'if(dot(ray, normalize(vNormal)) >= 0.) discard;')
		&& str_contains($grassSource, 'passing = above > .5*top + .1;')
	, 'A ray that leaves the grass again casts no shade, and the surface is never drawn from underneath'
);


grassCheck(
	str_contains($grassVertex, 'vInked = road.y >= 0. ? 1. : 0.;')
		&& str_contains($grassSource, 'if(vInked > 0. || dressed > 0.) {')
	, 'Pixels with no paint at either end of the ray look up none along it'
);

grassCheck(
	!str_contains($grassVertex, 'road.y < 4. ? 1. : 0.') && str_contains($grassSource, 'dressedMid')
	, 'The raised surface does not drop over paint, and each blade is held against the paint at its place'
);


grassCheck(
	str_contains($grassSource, 'uDots') && str_contains($grassSource, 'dotAt(')
	, 'The pass draws a dot where a distant blade stands'
);

grassCheck(
	str_contains($grassSource, 'uSnowCover') && str_contains($grassSource, 'uGrass')
	, 'A blade standing in snow keeps the grass color'
);

$grassDraw = file_get_contents((new ReflectionMethod(GrassShells::class, 'draw'))->getFileName());

grassCheck(
	!preg_match('/\$style\[\'density\'\]\s*\*/', $grassDraw)
	, 'Weather never changes the spacing of the blade lattice'
);

// Each surface layer says whether grass grows on it. The grass follows the lowest layer without grass and every layer
// above it, by their own height and slope limits, from the bottom up.
$coast = (new TerrainPhonics\Landscape(['preset' => 'coast']))->recipe();
$layers = SurfaceLayers::landscape($coast, new TerrainAppearance([]));

$row = static fn(SurfaceLayers $stack, string $id): array|false
	=> current(array_filter($stack->layers, static fn(array $row): bool => $row['id'] === $id));

$sand = $row($layers, 'sand');
$snow = $row($layers, 'snow');
$cleared = GrassShells::clear(GrassShells::style('coast'), $layers);

grassCheck(
	$sand !== false && $sand['grass'] === false && $snow['grass'] === false && $row($layers, 'grass')['grass'] === true
	, 'Coast grass does not grow on its sand or snow, and grows on its grassland'
);

grassCheck(
	$cleared['layers'] === [
		[
			0.
			, $sand['low']
			, $sand['high']
			, $sand['fade']
			, 1.
			, $sand['slopeLow']
			, $sand['slopeHigh']
			, $sand['slopeFade']
		]
		, [
			0.
			, $snow['low']
			, $snow['high']
			, $snow['fade']
			, 0.
			, $snow['slopeLow']
			, $snow['slopeHigh']
			, $snow['slopeFade']
		]
	]
	, 'The grass follows the sand, by its heights above the water, and the snow above it, leaving out the banded layer'
);

grassCheck(
	$cleared['above'] === GrassShells::style('coast')['above']
	, 'Following layers leaves the grass\'s own start above the water alone'
);

$rows = $layers->layers;

foreach($rows as $n => $one) if($one['id'] === 'sand') $rows[$n] = ['high' => 1., 'fade' => 2.] + $one;

$lower = new SurfaceLayers($rows, $layers->fields, $layers->bounce);

grassCheck(
	GrassShells::clear(GrassShells::style('coast'), $lower)['layers'][0][2] === 1.
	&& GrassShells::clear(GrassShells::style('coast'), $lower)['layers'][0][3] === 2.
	, 'Lowering the sand lowers where the grass gives way to it'
);

$growing = ['grass' => true, 'patternGrass' => true];
$everywhere = array_map(static fn(array $one): array => $growing + $one, $layers->layers);
$all = new SurfaceLayers($everywhere, $layers->fields, $layers->bounce);

grassCheck(
	GrassShells::clear(GrassShells::style('coast'), $all) === GrassShells::style('coast')
	, 'Where grass grows on every layer the grass follows none'
);

// A layer's pattern color may keep the grass off where the pattern shows, as red earth between scrub would.
$spotted = $everywhere;
$spotted[0] = ['pattern' => 'mottle', 'patternGrass' => false] + $spotted[0];
$half = GrassShells::clear(GrassShells::style('coast'), new SurfaceLayers($spotted, $layers->fields, $layers->bounce));
$plain = $spotted;
$plain[0] = ['pattern' => 'none'] + $plain[0];

grassCheck(
	$half['layers'][0][0] === .5
	&& GrassShells::clear(GrassShells::style('coast'), new SurfaceLayers($plain, $layers->fields, $layers->bounce))
		=== GrassShells::style('coast')
	, 'Past the mask a patterned layer grows half its grass when only its base color grows it, and a plain layer keeps'
		. ' its own'
);

$saved = [];

foreach($layers->layers as $one)
{
	unset($one['patternGrass']);
	$saved[] = $one;
}

$restored = new SurfaceLayers($saved, $layers->fields, $layers->bounce);

grassCheck(
	array_column($restored->layers, 'patternGrass') === array_column($restored->layers, 'grass')
	, 'A saved layer without a pattern color answer grows grass on it as on its base color'
);

try
{
	new SurfaceLayers([['patternGrass' => 1] + $layers->layers[0]], $layers->fields, $layers->bounce);
	$refused = false;
} catch(\InvalidArgumentException)
{
	$refused = true;
}

grassCheck($refused, 'Whether grass grows on a pattern color is yes or no');

$terrainSource = file_get_contents(dirname(__DIR__) . '/shaders/terrain.frag');
// A plain stack runs the shared layer loop. Shrubs make the stack compile layer by layer.
$simpleSource = MaterialShader::assemble($terrainSource, new SurfaceLayers($spotted, $layers->fields, $layers->bounce));
$shrubs = $spotted;
$shrubs[1] = ['field' => 'shrubs'] + $shrubs[1];
$shrubLayers = new SurfaceLayers($shrubs, $layers->fields, $layers->bounce);
$compiledSource = MaterialShader::assemble($terrainSource, $shrubLayers);

grassCheck(
	str_contains($simpleSource, 'float grows=layerGrass(i,pos,normal,footprint,beddingHeight,beddingPixel);')
	&& str_contains($simpleSource, 'materialGrass=mix(materialGrass,grows,mask*layerVisibility(i));')
	&& str_contains($simpleSource, 'return mix(base,spotted,layerPatternWeight(layer,')
	&& str_contains(
		$compiledSource
		, 'materialGrass=mix(materialGrass,mix(uLayerGrass[i],uLayerPatternGrass[i],(.55+.45*pattern)),amount);'
	)
	&& str_contains($compiledSource, 'color = vec4(materialGrass,0.,0.,1.);')
	, 'The grass mask takes each color\'s answer in the share its pattern shows'
);

$rockLayers = $layers->layers;

foreach($rockLayers as $n => $one) $rockLayers[$n]['grass'] = $one['id'] === 'exposed-rock';

$rockStack = new SurfaceLayers($rockLayers, $layers->fields, $layers->bounce);
$rockOnly = GrassShells::clear(GrassShells::style('coast'), $rockStack);

grassCheck(
	count($rockOnly['layers']) === 4 && array_column($rockOnly['layers'], 0) === [0., 1., 0., 0.]
	, 'Grass can grow on one layer alone, followed from the base up'
);

$lifted = GrassShells::clear(GrassShells::style('coast'), $layers, 25.);

grassCheck(
	$lifted['layers'][1][1] === $snow['low'] + 25. && $lifted['layers'][0][2] === $sand['high']
	, 'A raised journey landscape lifts heights above sea level, not heights above the water'
);

$regionSource = (new ReflectionClass(GrassShells::class))->getReflectionConstant('REGIONS')->getValue();

grassCheck(
	str_contains($grassSource, 'grid += bladeWarp(grid);')
	&& str_contains($grassSource, 'siteMost = max(site, layerCut(0, surfaceShare(vec3(reached.x, vGround, reached.y), steep)));')
	&& str_contains($grassSource, 'tall *= layerCut(0, surfaceShare(vec3(foot.x, vGround, foot.y), steep))/max(siteMost, .001);')
	&& str_contains($grassSource, 'layerCut(0, surfaceShare(vec3(vWorld.x, vGround, vWorld.z), steep))')
	&& str_contains($grassSource, 'layerCut(r, layerShare(r, vec3(vWorld.x, vGround, vWorld.z), steep))')
	&& str_contains($regionSource, 'smoothstep(cutoff - .03, cutoff + .03, share)')
	&& str_contains($regionSource, 'texture(uGrassMask')
	&& str_contains($regionSource, 'mix(layerShare(0, ground, steep), drawn')
	&& str_contains($regionSource, 'uLayerBands[' . 3 * GrassShells::MOST_LAYERS . ']')
	&& str_contains($regionSource, 'n = ' . (GrassShells::MOST_LAYERS - 1) . ';')
	, 'The shader holds each landscape\'s followed layers and works down them where the grass grows'
);

$mountain = SurfaceLayers::landscape((new Recipe(['preset' => 'mountain']))->values(), new TerrainAppearance([]));

grassCheck(
	$row($mountain, 'snow')['grass'] === false && $row($mountain, 'shore')['grass'] === false
	&& $row($mountain, 'talus-fans')['grass'] === false && $row($mountain, 'meadow')['grass'] === true
	, 'Patchy snow, shore and scree keep the grass off, since the grass follows their patches'
);

$steppe = SurfaceLayers::landscape(
	(new Recipe(['preset' => 'high-desert-steppe']))->values()
	, new TerrainAppearance([])
);

grassCheck(
	$row($steppe, 'sagebrush')['grass'] && !$row($steppe, 'sagebrush')['patternGrass']
	&& GrassShells::style('black-sand-coast')['cutoff'] === .5 && GrassShells::style('boreal-lakes')['cutoff'] === .5
	, 'Sagebrush keeps grass off the soil between its bushes, and two landscapes grow grass full or not at all'
);

$steppeSource = MaterialShader::assemble($terrainSource, $steppe);

grassCheck(
	$row($steppe, 'dry-washes')['mask'] === 'washes' && !$row($steppe, 'dry-washes')['grass']
	&& $row($steppe, 'wash-banks')['mask'] === 'wash-banks' && $row($steppe, 'wash-banks')['grass']
	&& $row($steppe, 'basin-flats')['grass'] && !$row($steppe, 'basin-flats')['patternGrass']
	&& str_contains($steppeSource, '#define MASK_WASHES') && str_contains($steppeSource, 'float washBed')
	&& !str_contains($compiledSource, '#define MASK_WASHES')
	, 'Steppe draws bare washes with shrubby banks across bunchgrass flats, and only a surface with washes works them out'
);

grassCheck(GrassShells::clear(null, $layers) === null, 'Where no grass grows there is nothing to clear');


echo "Terrain grass shells: $checks checks passed.\n";
