<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/autoload.php';
use TerrainPhonics\Fireworks;
use TerrainPhonics\Weather;

$checks = 0;

function expectFireworks(bool $condition, string $message): void
{
	global $checks;
	$checks++;

	if(!$condition) throw new RuntimeException($message);
}

// New weather has no show, and nothing asks for frames.
$quiet = new Weather;
expectFireworks($quiet->controls()['fireworks'] === 0, 'New weather has no fireworks');
expectFireworks(Fireworks::flying($quiet, 30.) === [], 'No shell flies without a show');
expectFireworks($quiet->fired() === [], 'No shell has been fired by hand');
expectFireworks(!$quiet->moving(1., 0.), 'A sky without a show asks for no frames');

// A show launches the rate it is set to, and the same clock gives the same shells.
$show = new Weather;
$show->edit(['fireworks' => 30], 0.);
expectFireworks($show->moving(1., 0.), 'A show asks for new frames');
$life = Fireworks::CLIMB + Fireworks::BURN;
$seen = [];
$most = 0;

for($time = 0.; $time < 600.; $time += .25)
{
	$flying = Fireworks::flying($show, $time);
	expectFireworks($flying === Fireworks::flying($show, $time), "The shells at $time seconds repeat");
	expectFireworks(count($flying) <= Fireworks::SHOWN, "No more than the drawn number fly at $time seconds");
	$most = max($most, count($flying));
	$last = INF;

	foreach($flying as [$seed, $age])
	{
		expectFireworks($age >= 0. && $age < $life, "A shell at $time seconds is in the air");
		expectFireworks($age <= $last, "Shells at $time seconds are listed oldest first");
		expectFireworks($seed >= 0 && $seed < 1 << 24, 'A seed fits the shader\'s float');
		$last = $age;
		$seen[$seed] = true;
	}
}

// Thirty a minute for ten minutes is 300 shells, and three more were already in the air at the start.
expectFireworks(count($seen) >= 298 && count($seen) <= 306, 'A show launches its rate: ' . count($seen));
expectFireworks($most >= 4 && $most <= 8, "Shells overlap in the air: $most");

// A busy show never lists more than can be drawn, and keeps the newest.
$show->edit(['fireworks' => 120], 0.);

for($time = 20.; $time < 60.; $time += .5)
{
	$flying = Fireworks::flying($show, $time);
	expectFireworks(count($flying) <= Fireworks::SHOWN, "A busy show stays within the drawn number at $time");
	expectFireworks($flying && $flying[count($flying) - 1][1] < 1., "A busy show keeps its newest shell at $time");
}

// Every shell's look is within its limits, every kind turns up, and a willow is gold.
$kinds = [];

for($seed = 0; $seed < 4000; $seed++)
{
	$look = Fireworks::shell($seed);
	expectFireworks($look === Fireworks::shell($seed), "Shell $seed repeats");
	expectFireworks($look['climb'] >= 1.7 && $look['climb'] <= Fireworks::CLIMB, "Shell $seed climbs in time");
	expectFireworks($look['burn'] >= 2.2 && $look['burn'] <= Fireworks::BURN, "Shell $seed burns in time");
	expectFireworks($look['height'] >= .8 && $look['height'] <= 1.2, "Shell $seed bursts near the set height");
	expectFireworks(max(array_map('abs', $look['aside'])) <= 30., "Shell $seed leaves near the site");
	expectFireworks(count($look['colors']) === 2, "Shell $seed has two colors");

	foreach($look['colors'] as $color)
	expectFireworks(count($color) === 3 && min($color) >= 0. && max($color) === 1., "Shell $seed has a bright color");

	if($look['kind'] === Fireworks::WILLOW)
	expectFireworks($look['colors'][0] === $look['colors'][1] && $look['burn'] === Fireworks::BURN, 'A willow is gold');

	$kinds[$look['kind']] = ($kinds[$look['kind']] ?? 0) + 1;
}

ksort($kinds);
expectFireworks(array_keys($kinds) === [0, 1, 2, 3, 4, 5], 'Every kind of shell turns up');
expectFireworks($kinds[Fireworks::PEONY] > 1000 && min($kinds) > 300, 'Round shells are the most common');

// A burst lights the land from the moment it opens and is dark two seconds on.
expectFireworks(Fireworks::light(-.1) === 0., 'A climbing shell sheds no light');
expectFireworks(Fireworks::light(0.) === 1., 'A burst is brightest as it opens');
expectFireworks(Fireworks::light(.5) < .3 && Fireworks::light(.5) > .2, 'A burst fades');
expectFireworks(Fireworks::light(2.) === 0. && Fireworks::light(9.) === 0., 'A burst goes dark');

// A shell fired by hand flies with no show, survives a save, and is gone once it burns out.
$hand = new Weather;
$hand->launch(100.);
[$when, $seed] = $hand->fired();
expectFireworks($when === 100. && $seed >= 0 && $seed < 1 << 24, 'A fired shell records its launch');

expectFireworks(Fireworks::flying($hand, 99.) === [], 'A fired shell is not in the air before its launch');
expectFireworks(Fireworks::flying($hand, 101.5) === [[$seed, 1.5]], 'A fired shell flies with no show');
expectFireworks(Fireworks::flying($hand, 100. + $life) === [], 'A fired shell burns out');
expectFireworks($hand->moving(101.1, 101.), 'A fired shell asks for new frames');
expectFireworks(!$hand->moving(100.1 + $life, 100. + $life), 'A burned-out shell asks for none');

$saved = $hand->snapshot(101.);
expectFireworks(Weather::valid($saved) && $saved['shell'] === [100., $seed], 'A save keeps a shell in the air');
expectFireworks(!isset($hand->snapshot(100. + $life)['shell']), 'A save drops a burned-out shell');
$other = new Weather;
$other->restore($saved, 500.);
expectFireworks(Fireworks::flying($other, 500.5) === [[$seed, 1.5]], 'A restored shell keeps its age');

foreach([['x', 1], [1.], [1., 2, 3], [INF, 1], [1., '2'], 'shell'] as $bad)
expectFireworks(!Weather::valid(['shell' => $bad] + $saved), 'A malformed shell is refused');

try
{
	$hand->launch(NAN);
	expectFireworks(false, 'A launch at no time is refused');
}
catch(InvalidArgumentException)
{
	expectFireworks(true, 'A launch at no time is refused');
}

// The show's controls keep to their limits, and an old save without them loads with no show.
$past = [['fireworks' => 121], ['fireworkSize' => 49], ['fireworkHeight' => 501], ['fireworkX' => 1e9]];

foreach([...$past, ['fireworkZ' => NAN]] as $bad)
{
	try
	{
		$show->edit($bad, 0.);

		expectFireworks(false, 'A setting past its limit is refused: ' . key($bad));
	}
	catch(InvalidArgumentException)
	{
		expectFireworks(true, 'A setting past its limit is refused');
	}
}

$show->edit(['fireworks' => 120, 'fireworkSize' => 300, 'fireworkHeight' => 80, 'fireworkX' => -5303.1], 0.);
$held = $show->controls();
expectFireworks($held['fireworkX'] === -5303.1 && $held['fireworkSize'] === 300, 'Settings within their limits hold');

$old = (new Weather)->snapshot(0.);
$added = ['fireworks', 'fireworkSize', 'fireworkHeight', 'fireworkX', 'fireworkZ'];

foreach($added as $name) unset($old['controls'][$name]);

expectFireworks(Weather::valid($old), 'A save from before fireworks is valid');
$loaded = new Weather;
$loaded->restore($old, 0.);
expectFireworks($loaded->controls()['fireworks'] === 0, 'A save from before fireworks has no show');
expectFireworks($loaded->controls()['fireworkHeight'] === 200, 'A save from before fireworks takes the default height');

// A journey finish is a finite show at a world-space site. Seeking it preserves both the shells and their ages.
$finish = new Weather;
$finish->startFinale(10., 1300., 72., -314., 160.);
$event = $finish->finale();
$shells = Fireworks::finale($event[0], 13., $event[5]);
expectFireworks(count($shells) === 4 && $finish->controls()['fireworks'] === 0, 'The finish fires its own volley');
expectFireworks(Fireworks::finale(10., 9., $event[5]) === [], 'No early finish shells');
expectFireworks($finish->moving(13., 12.9), 'A finish display draws frames');
$saved = $finish->snapshot(13.);
$copy = new Weather;
$copy->restore($saved, 130.);
$moved = $copy->finale();
expectFireworks(Fireworks::finale($moved[0], 130., $moved[5]) === $shells, 'A seek keeps the same volley');
$copy->translate(100., -80., 130.);
expectFireworks($copy->finale()[1] === 1400. && $copy->finale()[3] === -394., 'The show follows an origin change');
expectFireworks(!Weather::valid(['finale' => [10.,0.,0.,0.,160.,-1]] + $saved), 'A corrupt display seed is refused');
$end = 10. + Fireworks::FINALE_LIFE;

expectFireworks(
	!$finish->moving($end + .1, $end) && !isset($finish->snapshot($end)['finale'])
	, 'Spent fireworks go idle'
);

expectFireworks(Fireworks::finale(10., $end + .01, $event[5]) === [], 'The last tail expires');

// A directed display samples the current view for each new launch and fixes that site's coordinates.
$last = null;
$gaps = [];
$lean = $upright = 0;

for($i = 0; $i < Fireworks::JOURNEY_COUNT; $i++)
{
	$at = Fireworks::journeyDelay(42, $i);

	if($last !== null) $gaps[] = $at - $last;

	$last = $at;
	[$dx,$dz] = Fireworks::journeyDrift(Fireworks::journeySeed(42, $i), 160.);

	if(hypot($dx, $dz) > 40.) $lean++;

	if(hypot($dx, $dz) < 8.) $upright++;
}

expectFireworks(
	min($gaps) > 0. && min($gaps) < .08 && max($gaps) > .45 && $last > 23. && $last < 24.
	, 'Short clusters and longer pauses keep all launch times ordered within the show.'
);

expectFireworks($lean > 20 && $upright > 40, 'The display mixes plainly angled comets with nearly vertical ones.');
$show = new Weather;
$show->startFinale(0., 1000., 1., 0., 120., directed:true);
$planned = 0;
$most = 0;
$before = [];

for($tick = 0; $tick < 24 * 60; $tick++)
{
	$now = $tick / 60.;

	$show->advanceFinale($now, static function($i, $seed) use(&$planned) {
		$planned++;

		return $i === 48 ? null : [1000.,2.,10. * $i,110.];
	});

	$live = $show->finaleShells($now);
	$most = max($most, count($live));

	if($tick === 600)
	{
		$before = $live;
		$saved = $show->snapshot($now);
		expectFireworks(Weather::valid($saved), 'The arc and open-view skips survive serialization.');
		$copy->restore($saved, 100.);

		expectFireworks(
			$copy->finaleShells(100.) === $live
			, 'Seeking a display keeps all airborne shell positions and ages.'
		);

		$copy->translate(100., -80., 100.);

		expectFireworks(
			$copy->finaleShells(100.)[0][2] === [1100.,2.,$live[0][2][2] - 80.,110.]
			, 'The whole arc follows an origin shift.'
		);
	}
}

expectFireworks($planned === 120 && $most <= 35 && count($before) > 20, 'Only the live volley stays in memory.');
expectFireworks(count($show->finaleShells(26.)) > 0, 'The final volley is still burning after the launch sequence.');
$show->advanceFinale(30., static fn() => null);
expectFireworks(!$show->finale() && !$show->moving(31., 30.), 'The finale clears itself after the last tail.');

echo "Fireworks: $checks checks passed.\n";
