<?php
declare(strict_types=1);
require dirname(__DIR__) . '/autoload.php';

use TerrainPhonics\Atmosphere;

$checks = 0;

$expect = static function(bool $condition, string $message) use (&$checks): void {
	$checks++;

	if(!$condition) throw new RuntimeException($message);
};

$atmosphere = new Atmosphere(['sunDirection' => [0,1,0]]);
$zenith = $atmosphere->transmittance(0, 1);
$horizon = $atmosphere->transmittance(0, 0);
$high = $atmosphere->transmittance(10000, 1);
$expect($zenith[0] > $zenith[1] && $zenith[1] > $zenith[2], 'Rayleigh extinction attenuates blue most strongly');

for($channel = 0; $channel < 3; $channel++)
{
	$expect($horizon[$channel] < $zenith[$channel], 'longer horizon optical path has more extinction');
	$expect($high[$channel] > $zenith[$channel], 'high-altitude sun crosses less dense atmosphere');
}

$expect($atmosphere->transmittance(10, -1) === [0.0,0.0,0.0], 'planet blocks rays toward the ground');
$expect($atmosphere->transmittance(80000, 1) === [1.0,1.0,1.0], 'outward ray at atmosphere top is unattenuated');
$expect($atmosphere->transmittance(-100, 1) === $zenith, 'below-sea-level altitude remains stable');
$molecular = new Atmosphere(['mie' => 0, 'ozone' => [0, 0, 0]]);
$numeric = $molecular->transmittance(0, 1, 256);
$params = $molecular->uniforms();
$integral = $params['rayleighHeight'] * (1 - exp(-$params['atmosphereHeight'] / $params['rayleighHeight']));

foreach($params['rayleigh'] as $channel => $beta)
$expect(
	abs($numeric[$channel] - exp(-$beta * $integral)) < 2e-5
	, 'zenith numerical transmittance matches the closed-form exponential density integral'
);

$lut = $atmosphere->transmittanceLut(32, 12, 32);

$expect(
	count($lut['data']) === 32 * 12 * 3 && strlen($lut['bytes']) === 32 * 12 * 16
	, 'GPU float texture data has exact dimensions'
);

$expect(strlen($lut['rgba8']) === 32 * 12 * 4, 'GPU byte texture has exact dimensions');

$expect(
	$atmosphere->transmittanceLut(32, 12, 32)['generation'] === $lut['generation']
	, 'repeated texture requests reuse cached numerical integration'
);

$atmosphere->setSun([1,.05,0]);

$expect(
	$atmosphere->transmittanceLut(32, 12, 32)['generation'] === $lut['generation']
	, 'moving the sun does not invalidate the physical transmittance cache'
);

$atmosphere->setHaze(2);

$expect(
	$atmosphere->transmittanceLut(32, 12, 32)['generation'] > $lut['generation']
	, 'changing aerosol density rebuilds the transmittance cache'
);

$expect($atmosphere->transmittance(0, 1)[0] < $zenith[0], 'higher aerosol density reduces direct light');
$atmosphere->setHaze(1);
$atmosphere->setSun([0,1,0]);
$blueSky = $atmosphere->sky([1,.8,0]);
$expect($blueSky[2] > $blueSky[0], 'daytime sky away from the sun is blue in linear radiance');
$disk = $atmosphere->sky([0,1,0]);
$expect(array_sum($disk) > 100 * array_sum($blueSky), 'finite solar disk contributes high dynamic range light');
$atmosphere->setSun([1,.02,0]);
$sunset = $atmosphere->transmittance(0, .02);
$expect($sunset[0] > 2 * $sunset[2], 'low-angle direct sunlight becomes warm');

foreach([0,.01,2000,80000,1e6] as $altitude)
foreach([[0,1,0],[1,0,0],[1,-.01,0]] as $direction)
{
	$rgb = $atmosphere->sky($direction, $altitude);

	$expect(
		count(array_filter($rgb, static fn($value) => is_finite($value) && $value >= 0)) === 3
		, 'sky radiance remains finite at atmosphere and horizon boundaries'
	);
}

$dark = Atmosphere::toneMap([0,0,0]);
$bright = Atmosphere::toneMap([1,2,100]);
$expect($dark === [0.0,0.0,0.0], 'zero radiance remains black');
$expect($bright[0] < $bright[1] && $bright[1] < $bright[2] && $bright[2] <= 1, 'tone mapping is monotone and bounded');
$expect(Atmosphere::toneMap([1,2,100], 0) === [0.0,0.0,0.0], 'zero exposure is black');
$atmosphere->setSun([0,-1,0], 0);
$sky = $atmosphere->sky([0,1,0]);
$expect($sky[2] > $sky[1] && $sky[1] > $sky[0] && $sky[0] > 0, 'full night has blue sky glow');
$expect($atmosphere->sky([1,0,0])[2] > $sky[2], 'night horizon glows above the zenith');
$atmosphere->setSun([1,-.085,0], 0);
$twilight = $atmosphere->uniforms()['nightVisibility'];
$expect($twilight > .45 && $twilight < .55, 'stars and ambient light fade continuously through dusk');
$atmosphere->setSun([1,0,0], 0);
$expect($atmosphere->uniforms()['nightVisibility'] === 0.0, 'daylight hides the night sky');
$atmosphere->setSun([0,-1,0], 0);
$atmosphere->setNightGlow(0);
$expect($atmosphere->uniforms()['nightVisibility'] === 1.0, 'stars remain visible with the fill off');
$expect($atmosphere->sky([0,1,0]) === [0.0,0.0,0.0], 'zero solar irradiance yields zero scattered radiance');
$vacuum = ['rayleigh' => [0.,0.,0.], 'mie' => 0., 'ozone' => [0.,0.,0.], 'sunDirection' => [0.,1.,0.]];
$solar = new Atmosphere($vacuum);
$expect($solar->uniforms()['angularRadius'] === .00935, 'The default solar radius is twice the original radius.');
$inside = $solar->sky([sin(.008),cos(.008),0.])[0];
$outside = $solar->sky([sin(.011),cos(.011),0.])[0];

$expect(
	$inside > 1000 && $outside === 0. && abs($inside * 2 * M_PI * (1 - cos(.00935)) - 20.) < 1e-8
	, 'The enlarged disk ends at its angular radius and retains the integrated solar irradiance.'
);

$solar->setDiskSize(150., 100.);

$expect(
	abs($solar->uniforms()['angularRadius'] - .00935 * 1.5) < 1e-12 && $solar->sky([sin(.012),cos(.012),0.])[0] > 1000.
	, 'At the zenith only the base disk size applies.'
);

$solar->setSun([1.,0.,0.]);
$solar->setMoonPhase(Atmosphere::SYNODIC_MONTH / 4.);

$expect(
	abs($solar->uniforms()['angularRadius'] - .00935 * 3.) < 1e-12
	, 'At the horizon the extra size is multiplicative.'
);

$moon = $solar->moon();

$expect(
	$moon['direction'][1] > .26 && abs($moon['angularRadius'] - .00935 * 1.5) < 1e-12
	, 'A high moon keeps its own size while the sun is on the horizon.'
);

$solar->setSun([1.,.1,0.]);

$expect(
	$solar->uniforms()['angularRadius'] < .00935 * 3. && $solar->uniforms()['angularRadius'] > .00935 * 1.5
	, 'The extra size eases between the horizon and 15 degrees.'
);

$solar->setDiskSize(100., 0.);

$expect(
	$solar->moon()['angularRadius'] === .00935 && $solar->uniforms()['angularRadius'] === .00935
	, 'Neutral settings restore both authored disks.'
);

$mist = ['bottom' => 100.,'top' => 120.,'density' => 5.,'color' => '#ff0000'];
$upper = ['bottom' => 105.,'top' => 130.,'density' => 2.,'color' => '#0000ff'];
$air = new Atmosphere($vacuum + ['layers' => [$mist,$upper]]);

foreach([[0., .15], [110., .0948], [120., .0176], [130., 0.]] as [$eye,$tau])
$expect(
	abs($air->transmittance($eye, 1, 8)[0] - exp(-$tau)) < 1e-7
	, 'Vertical sunlight integrates the tapered density of thin and overlapping shells.'
);
$horizonDistance = sqrt((120. - 110.) * (2. * 6371000 + 110. + 120.));
$air->setLayers([['density' => .05] + $mist]);
// Numerical reference along a curved, grazing ray, independent of the renderer's polynomial integral.
$column = 0.;

for($i = 0; $i < 2000; $i++)
{
	$d = ($i + .5) * $horizonDistance / 2000;
	$h = (hypot(6371000 + 110., $d) - 6371000 - 100.) / 20.;
	$column += 6 * $h * (1 - $h) * $horizonDistance / 2000;
}

$expect(
	abs($air->transmittance(110., 0., 8)[0] - exp(-.00005 * $column)) < 1e-6
	, 'The tapered horizontal column follows the curvature of its layer.'
);

$below = new Atmosphere($vacuum + ['layers' => [['bottom' => -500.,'top' => -100.,'density' => 1.]]]);

foreach([[-600.,.4],[-500.,.4],[-300.,.2],[-100.,0.],[0.,0.]] as [$eye,$depth])
$expect(
	abs($below->transmittance($eye, 1., 8)[0] - exp(-$depth)) < 2e-6
	, 'Sunlight includes only the haze above the signed sample height.'
);
$expect($air->transmittance(130., 1.) === [1.,1.,1.], 'Looking up above the mist leaves the ray clear.');
$air->setLayers([$mist]);
$air->setSun([1.,.6,0.]);
$c = $air->sky([0.,1.,0.], 0., 8);
$expect($c[0] > .01 && $c[1] === 0. && $c[2] === 0., 'A 20-meter band between regular samples scatters its own color.');
$generation = $air->transmittanceLut(8, 4, 8)['generation'];
$mist['color'] = '#0000ff';
$air->setLayers([$mist]);
$c = $air->sky([0.,1.,0.], 0., 8);

$expect(
	$air->transmittanceLut(8, 4, 8)['generation'] === $generation && $c[0] === 0. && $c[2] > .01
	, 'Recoloring changes sky radiance and reuses the direct-light texture.'
);

$air->setLayers([['enabled' => false] + $mist]);

$expect(
	$air->transmittanceLut(8, 4, 8)['generation'] > $generation && $air->transmittance(0., 1.) === [1.,1.,1.] && $air
		->layers()[0]['color'] === '#0000ff'
	, 'Hiding a layer restores clear air and keeps its authored values.'
);

foreach([
	[
		[
			'top' => 0
		]
	]
	, [
		[
			'density' => -1
		]
	]
	, [
		[
			'density' => INF
		]
	]
	, [
		[
			'color' => 'orange'
		]
	]
	, array_fill(0, 7, [])
] as $invalid)
{
	$before = $air->layers();

	try
	{
		$air->setLayers($invalid);
		$expect(false, 'Invalid atmosphere layers should fail');
	}
	catch(InvalidArgumentException)
	{
		$expect($before === $air->layers(), 'Invalid layer edits preserve the previous atmosphere.');
	}
}

// The sky's diffuse light on terrain comes from the model's own sky.
$sky = new Atmosphere;

$fill = static function(Atmosphere $a, float $degrees): array {
	$e = deg2rad($degrees);
	$a->setSun([.6 * cos($e), sin($e), .8 * cos($e)]);

	return $a->uniforms()['skyAmbient'];
};

$noon = $fill($sky, 60.);
$low = $fill($sky, 8.);
$dusk = $fill($sky, -3.);

$expect(
	$noon[2] > $noon[1] && $noon[1] > $noon[0] && $noon[2] > .4
	, 'A high sun lights the ground with a strong blue sky'
);

$expect($low[2] / $low[0] < $noon[2] / $noon[0] && $low[2] < $noon[2], 'A low sun gives a dimmer, less blue sky light');
$expect(max($dusk) < .05, 'Sky light fades after sunset');
$e = deg2rad(35.5);
$sky->setSun([0., sin($e), cos($e)]);
$middle = $sky->uniforms()['skyAmbient'];
$sky->setSun([cos($e), sin($e), 0.]);
$expect($sky->uniforms()['skyAmbient'] === $middle, 'Sky light on level ground ignores the sun azimuth');
$a35 = $fill($sky, 35.);
$a36 = $fill($sky, 36.);

$expect(
	abs($middle[2] - .5 * ($a35[2] + $a36[2])) < 1e-12
	, 'Sky light interpolates between whole degrees of elevation'
);

$sky->setSkyLight(.5);
$half = $fill($sky, 35.);
$expect(abs($half[1] - .5 * $a35[1]) < 1e-12, 'The sky-light setting scales the fill');
$sky->setSkyLight(1.);
$sky->setHaze(3.);
$expect($fill($sky, 35.) !== $a35, 'Haze changes the sky light');

try
{
	$sky->setSkyLight(-1.);
	$expect(false, 'A negative sky light must fail');
}
catch(InvalidArgumentException)
{
	$expect(true, 'A negative sky light fails');
}

// Sky color scales molecular scattering against the default zenith color.
$colored = new Atmosphere;
$colored->setSkyColor(Atmosphere::DEFAULT_SKY_COLOR);
$generation = $colored->transmittanceLut(8, 4, 8)['generation'];

$expect(
	$colored->uniforms()['rayleigh'] === Atmosphere::DEFAULT_RAYLEIGH
	, 'The default sky color keeps the default scattering'
);

$expect(
	$colored->transmittanceLut(8, 4, 8)['generation'] === $generation
	, 'An unchanged sky color keeps the sunlight texture'
);

$colored->setSkyColor('#2C4FA8');
$royal = $colored->uniforms()['rayleigh'];

$expect(
	$colored->skyColor() === '#2c4fa8' && $royal[2] / $royal[0] > Atmosphere::DEFAULT_RAYLEIGH[
		2
	] / Atmosphere::DEFAULT_RAYLEIGH[0]
	, 'A royal blue sky scatters blue more strongly against red'
);

$expect($colored->transmittanceLut(8, 4, 8)['generation'] > $generation, 'A new sky color rebuilds sunlight');

$expect(
	$royal[0] < Atmosphere::DEFAULT_RAYLEIGH[0] && $royal[2] / $royal[1] <= (Atmosphere::DEFAULT_RAYLEIGH[
		2
	] / Atmosphere::DEFAULT_RAYLEIGH[1]
	) ** 1.25 + 1e-12
	, 'The scattering law stays within a fifth-power fit, however blue the chosen color'
);

$e = deg2rad(1.);
$colored->setSun([0., sin($e), cos($e)]);
$glow = $colored->sky([0., sin(deg2rad(2.)), cos(deg2rad(2.))], 0., 48);
$low = $colored->transmittance(0., sin(deg2rad(2.)));

$expect(
	$glow[0] >= $glow[1] && $glow[1] > $glow[2] && $low[0] > $low[1] && $low[1] > $low[2]
	, 'A deep blue sky still gives a warm sunset glow and reddened sunlight'
);

$alpine = new Atmosphere;
$alpine->setSkyColor('#41659a');
$e = deg2rad(35.);
$alpine->setSun([0., sin($e), cos($e)]);
$zenith = Atmosphere::toneMap($alpine->sky([0.,1.,0.], 0., 64));

foreach([0x41, 0x65, 0x9a] as $c => $wanted)
$expect(
	abs($zenith[$c] * 255 - $wanted) < 12
	, 'A sky color the scattering law can reach displays close to it at the zenith'
);
$pale = new Atmosphere;
$pale->setSkyColor('#8fa6bd');
$expect($pale->uniforms()['rayleigh'][0] > Atmosphere::DEFAULT_RAYLEIGH[0], 'A pale sky scatters more red');

foreach(['blue', '#12345', '#gg0000'] as $invalid)
{
	try
	{
		$pale->setSkyColor($invalid);
		$expect(false, 'An invalid sky color must fail');
	}
	catch(InvalidArgumentException)
	{
		$expect($pale->skyColor() === '#8fa6bd', 'An invalid sky color keeps the previous one');
	}
}

// Eyes adapt to a shadow by the ratio of sunlit to shaded level ground.
$adapt = new Atmosphere;
$ratios = [];

foreach([60., 35., 15., 5., 1.] as $degrees)
{
	$e = deg2rad($degrees);
	$adapt->setSun([0., sin($e), cos($e)]);
	$ratios[] = $adapt->shadeAdaptation();
}

$sorted = $ratios;
rsort($sorted);

$expect(
	$sorted === $ratios && $ratios[1] > 9 && $ratios[1] < 14 && $ratios[4] < 1.2
	, 'Shade adaptation falls from about 11 at 35 degrees to one at sunset'
);

$adapt->setSun([0., -.1, 1.]);
$expect($adapt->shadeAdaptation() === 1.0, 'After sunset the shade adaptation is one');
$e = deg2rad(35.);
$adapt->setSun([0., sin($e), cos($e)]);
$adapt->setSkyLight(2.);
$expect($adapt->shadeAdaptation() < $ratios[1], 'More sky light leaves less to adapt to');

// Ozone absorbs green and red along long sunlight paths and barely touches the noon sun.
$clear = new Atmosphere(['ozone' => [0., 0., 0.]]);
$ozone = new Atmosphere;
$sunset = [$clear->transmittance(0., sin(deg2rad(2.))), $ozone->transmittance(0., sin(deg2rad(2.)))];
$noon = [$clear->transmittance(0., 1.), $ozone->transmittance(0., 1.)];

$expect(
	$sunset[1][1] < .9 * $sunset[0][1] && $sunset[1][2] > .97 * $sunset[0][2]
	, 'Ozone takes green out of a setting sun'
);

$expect($noon[1][1] > .95 * $noon[0][1], 'Ozone barely dims the noon sun');

try
{
	new Atmosphere(['ozone' => [0., -1., 0.]]);
	$expect(false, 'Negative ozone must fail');
}
catch(InvalidArgumentException)
{
	$expect(true, 'Negative ozone fails');
}

// Haze color tints aerosol scattering without touching sunlight.
$dust = new Atmosphere;
$e = deg2rad(35.);
$dust->setSun([0., sin($e), cos($e)]);
$generation = $dust->transmittanceLut(8, 4, 8)['generation'];
$before = $dust->sky([0.,.2,1.], 0., 24);
$sun = $dust->transmittance(0., .5);
$dust->setHazeColor('#ffffff');
$expect($dust->sky([0.,.2,1.], 0., 24) === $before, 'White haze reproduces the neutral sky');
$dust->setHazeColor('#d9b380');
$after = $dust->sky([0.,.2,1.], 0., 24);

$expect(
	$dust->hazeColor() === '#d9b380' && $after[0] === $before[0] && $after[2] < $before[2]
	, 'Warm haze keeps its red glow toward the sun and scatters less blue'
);

$dust->setHazeColor('#808080');
$expect($dust->sky([0.,.2,1.], 0., 24) === $before, 'Gray haze is neutral: the haze setting alone sets its strength');
$dust->setHazeColor('#d9b380');

$expect(
	$dust->transmittance(0., .5) === $sun && $dust->transmittanceLut(8, 4, 8)['generation'] === $generation
	, 'Haze color leaves sunlight and its texture unchanged'
);

$expect($dust->uniforms()['hazeColor'][2] < $dust->uniforms()['hazeColor'][0], 'Haze color uploads as linear channels');

try
{
	new Atmosphere(['hazeColor' => [1., 1.2, 1.]]);
	$expect(false, 'Haze brighter than white must fail');
}
catch(InvalidArgumentException)
{
	$expect(true, 'Haze channels above one fail');
}

$sky = new Atmosphere;

foreach([0., 5.5, 6., 12., 18., 23.99] as $hour)
{
	$angles = Atmosphere::sunAtHour($hour);
	$a = deg2rad($angles['azimuth']);
	$e = deg2rad($angles['elevation']);
	$sun = [sin($a) * cos($e), sin($e), cos($a) * cos($e)];
	$sky->setSun($sun);
	$expect(abs($sky->solarHour() - $hour) < 1e-9, 'A full day of sun angles round trips to the selected hour');
	[$x, $y, $z] = $sky->celestialBisector();
	$expect(abs($x * $x + $y * $y + $z * $z - 1.) < 1e-12, 'Celestial rotation preserves angular distances');
	// Reflect the east axis twice and check its projected east component throughout the day.
	$expect(abs(2. * $x * $x - 1. - cos($hour * M_PI / 12.)) < 1e-10, 'The stellar frame turns once per solar day');
}

$expect(
	Atmosphere::sunAtHour(6.)['azimuth'] === 90. && Atmosphere::sunAtHour(18.)['azimuth'] === 270.
	, 'Sunrise is east and sunset is west'
);

$sky->setSun([1.,.04,0.]);
$expect($sky->starVisibility() === 0., 'Default field waits until sunset');
$sky->stars = new TerrainPhonics\Starfield(200., 100., 0.);

$expect(
	$sky->starVisibility() > 0. && $sky->uniforms()['nightVisibility'] === 0.
	, 'Brighter stars appear before sunset while the ground stays daylit'
);

$expect($sky->starsMoving(10., 9.) && !$sky->starsMoving(10., 10.), 'Visible twinkle uses simulation time');
$sky->setSun([0.,1.,0.]);
$expect(!$sky->starsMoving(10., 9.), 'A daylight view sleeps');
$sky->setSun([1.,-.25,0.]);
$strong = new TerrainPhonics\Starfield(100., 300., 0.);
$refused = false;

try { new TerrainPhonics\Starfield(100., 300.5, 0.); } catch(InvalidArgumentException) { $refused = true; }

$expect($strong->twinkle === 300. && $refused, 'Twinkle runs to 300 percent and no further');
$sky->stars = new TerrainPhonics\Starfield(0., 0., 6.);
$starts = [];
$previous = null;

for($tick = 0; $tick < 6000; $tick++)
{
	$t = $tick * .01;
	$event = $sky->stars->meteor($t);

	if($event && !$previous) $starts[] = $event[0];

	if(!$event && $previous) $expect($sky->starsMoving($t, $t - .01), 'Last visible meteor frame is erased');

	$previous = $event;
}

$expect(
	count(array_unique($starts)) === 6 && count($starts) === 6 && $sky->starVisibility() === 0.
	, 'Six meteors per minute independent of ordinary star brightness'
);

// At a long elapsed time a fractional rate changing on every frame used to run the streak backwards.
$fullRate = new TerrainPhonics\Starfield(0., 0., 60.);
$star = $fullRate;

for($i = 0; $i < 60; $i++)
{
	$t = 600. + ($i + .25) / 60.;
	$star = $star->withControls(0., 0., 8.424 - $i * .002, $t);
	$expect($star->meteor($t) === $fullRate->meteor($t), 'Editing the rate preserves the scheduled flight.');
	$restored = new TerrainPhonics\Starfield(...$star->snapshot($t));
	$expect($star->meteor($t) === $restored->meteor($t), 'Seeking restores the same flight and progress.');
}

$sky->stars = $fullRate->withControls(0., 0., 0., 600.5);

$expect(
	$sky->stars->meteor(600.5) !== null && $sky->starsMoving(600.99, 600.5) && $sky->stars->meteor(601.5) === null
	, 'Switching off lets the last streak finish and erase.'
);

// Past 60 a minute, more lanes fly at once without moving the first lane's flights.
$shower = new TerrainPhonics\Starfield(0., 0., 300.);
$busy = new TerrainPhonics\Starfield(0., 0., 150.);
$seen = $half = [];
$most = 0;
$sameFirstLane = $onlyOne = true;

for($tick = 0; $tick < 6000; $tick++)
{
	$t = 1200. + $tick * .01;
	$flying = $shower->meteors($t);
	$most = max($most, count($flying));

	foreach($flying as [$id]) $seen[$id] = true;

	foreach($busy->meteors($t) as [$id]) $half[$id] = true;

	$first = $fullRate->meteor($t);
	$sameFirstLane = $sameFirstLane && $shower->meteor($t) === $first;
	$onlyOne = $onlyOne && $fullRate->meteors($t) === ($first === null ? [] : [$first]);
}

$refused = false;

try { new TerrainPhonics\Starfield(0., 0., 300.5); } catch(InvalidArgumentException) { $refused = true; }

$expect(
	count($seen) === 300 && count($half) === 150 && $most > 1 && $most <= 5 && $refused
	, 'Three hundred meteors a minute is the most, flown up to five at once, and 150 fly exactly 150.'
);

$expect(
	$sameFirstLane && $onlyOne
	, 'Raising the rate past 60 leaves the first 60 on their timeline, and 60 flies one at a time.'
);

$sky->stars = $shower;
$expect($sky->starsMoving(1200.5, 1200.49), 'A shower keeps the sky repainting.');
$rare = new TerrainPhonics\Starfield(0., 0., .5);
$count = 0;

for($second = 0; $second < 60000; $second++) if($rare->meteor($second + .5) !== null) $count++;
$expect(abs($count - 500) < 75, 'Half a meteor per minute produces about 500 streaks in 1000 minutes.');

$sky->stars = new TerrainPhonics\Starfield;
$expect($sky->stars->meteor(1.) === null && !$sky->starsMoving(12., 11.), 'Default sky is steady between frames');

$source = new Atmosphere;
$source->setHaze(1.4);
$job = $source->prepareOptics(17.5);
$steps = iterator_count($job);
$prepared = $job->getReturn();
$live = clone $source;
$live->setSun([0., .3, 1.]);
$live->usePreparedOptics($prepared);
$expected = $source->transmittanceLut(64, 16, 24);

$expect(
	$steps > 1 && $live->transmittanceLut(64, 16, 24)['bytes'] === $expected['bytes']
	, 'Staged integration yields and produces identical transmission for a moving sun.'
);

$live->setHaze(2.8);
$live->usePreparedOptics($prepared);
$changed = $live->transmittanceLut(64, 16, 24);

$expect(
	$changed['generation'] > $expected['generation'] && $changed['bytes'] !== $expected['bytes']
	, 'A haze edit rejects the stale arrival table and preserves the local generation.'
);

$sky = new TerrainPhonics\Atmosphere;

$dot = static fn(array $a, array $b): float => $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2];

$angle = static fn(array $a, array $b): float => rad2deg(acos(max(-1., min(1., $dot($a, $b)))));
$sky->setSun([0., -.21, 1.]);
$full = $sky->moon();

$expect(
	$angle($full['direction'], [0., .21 / sqrt(1.0441), -1. / sqrt(1.0441)]) < 12. && $full['lit'] > .99
	, 'A full moon sits nearly opposite the sun and is fully lit.'
);

$expect(
	$full['direction'][1] > .1 && $sky->moonlight() > .998
	, 'With the sun 12 degrees down a full moon is up and keeps the whole night fill.'
);

$sky->setMoonPhase(0.);
$new = $sky->moon();

$expect(
	$angle($new['direction'], [0., -.21 / sqrt(1.0441), 1. / sqrt(1.0441)]) > 4.9 && $new['lit'] < .002
	, 'A new moon passes beside the sun, never over it, and is dark.'
);

$expect(abs($sky->moonlight() - .35) < 1e-9, 'A new moon leaves 35% of the night fill.');
$sky->setMoonPhase(TerrainPhonics\Atmosphere::SYNODIC_MONTH / 4);
$quarter = $sky->moon();
$expect(abs($quarter['lit'] - .5) < .05, 'At first quarter about half the disc is lit.');
$frame = $quarter['direction'];

$expect(
	abs($dot($quarter['up'], $frame)) < 1e-9 && abs($dot($quarter['right'], $frame)) < 1e-9 && abs(
		$dot($quarter['up'], $quarter['right'])
	) < 1e-9
	, 'The disc axes lie across the line of sight.'
);

$sky->setSun([0., sin(.9599311), -cos(.9599311)]);
$atPole = $sky->moon();
$expect(abs($dot($atPole['up'], $atPole['direction'])) < 1e-9, 'A moon at the pole still has disc axes.');
$refused = false;

try { $sky->setMoonPhase(30.); } catch(InvalidArgumentException) { $refused = true; }

$expect($refused, 'A phase past one synodic month is refused.');

// A road can use the opposite map bearing while authored time and the lunar phase stay geographic.
$sky = new Atmosphere;
$sky->setSun([1., .13, .2]);
$sky->setMoonPhase(5.);
$hour = $sky->solarHour();
$moon = $sky->moon();
$light = $sky->sky([1., .13, .2]);
$sky->reverseNorth = true;

$expect(
	$sky->solarHour() === $hour && $sky->sky([-1., .13, -.2]) === $light
	, 'Changing map bearing rotates the lit horizon at the same local hour.'
);

foreach(['direction','up','right'] as $axis)
$expect($sky->moon()[$axis] === $sky->mapDirection($moon[$axis]), 'The whole lunar disc shares the map bearing.');

// A rainbow is drawn only in two bands of the view. The table of what a raindrop does must hold no light outside
// them, or a bow's soft edges would be cut where a band ends.
$drops = file_get_contents(dirname(__DIR__) . '/textures/sky-optics.rgba8');
$lit = [];

foreach([0, 1] as $bow)
for($i = 0; $i < 1024; $i++)
{
	if(substr($drops, 4 * (1024 * $bow + $i), 3) === "\0\0\0") continue;

	$degrees = 20 + 42 * ($i + .5) / 1024;
	$lit[$bow] = [min($lit[$bow][0] ?? 90., $degrees), max($lit[$bow][1] ?? 0., $degrees)];
}

foreach(TerrainPhonics\SkyOptics::BOW_BANDS as $bow => [$inner, $outer])
$expect(
	isset($lit[$bow]) && $lit[$bow][0] - $inner >= .25 && $outer - $lit[$bow][1] >= .25
	, 'Each bow\'s light lies inside the band it is drawn in, with a quarter of a degree to spare.'
);

echo "Atmosphere: {$checks} checks passed\n";
