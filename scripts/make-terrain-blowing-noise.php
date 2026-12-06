<?php
declare(strict_types=1);

// Make the noise picture blown sand and snow are drawn from: packages/terrain-phonics/textures/blowing-noise.r8,
// 128 by 128 pixels of one byte each, repeating edge to edge.
//
//   php scripts/make-terrain-blowing-noise.php           write the picture
//   php scripts/make-terrain-blowing-noise.php --check   fail if the file no longer matches what this makes
//
// Three layers of smooth noise are added, of 32, 64 and 128 cells across, each weaker than the last, and the
// contrast is raised. The coarse layers give a streamer its length and the fine ones its ragged edge. The cloud's
// noise picture has one smooth layer only, and streamers drawn from it come out as clean wandering lines.

const SIZE = 128;

mt_srand(20261206);
$lattices = [];

foreach([32, 64, 128] as $cells)
{
	$values = [];

	for($i = 0; $i < $cells * $cells; $i++) $values[] = mt_rand() / mt_getrandmax();

	$lattices[] = [$cells, $values];
}

$weights = [.57, .29, .14];
$bytes = '';

for($y = 0; $y < SIZE; $y++)
for($x = 0; $x < SIZE; $x++)
{
	$sum = 0.;

	foreach($lattices as $octave => [$cells, $values])
	{
		$u = $x / SIZE * $cells;
		$v = $y / SIZE * $cells;
		$i = (int)floor($u);
		$j = (int)floor($v);
		$fx = ($u - $i) ** 2 * (3 - 2 * ($u - $i));
		$fy = ($v - $j) ** 2 * (3 - 2 * ($v - $j));

		$at = static fn(int $a, int $b): float => $values[($b % $cells) * $cells + $a % $cells];

		$sum += $weights[$octave] * (
			($at($i, $j) * (1 - $fx) + $at($i + 1, $j) * $fx) * (1 - $fy)
			+ ($at($i, $j + 1) * (1 - $fx) + $at($i + 1, $j + 1) * $fx) * $fy
		);
	}

	$bytes .= chr((int)round(255 * min(1., max(0., ($sum - .5) * 1.7 + .5))));
}

$file = dirname(__DIR__) . '/packages/terrain-phonics/textures/blowing-noise.r8';

if(in_array('--check', $argv, true))
{
	if(!is_file($file) || file_get_contents($file) !== $bytes)
	{
		fwrite(STDERR, "Stale blowing-noise.r8\n");

		exit(1);
	}

	echo "Blowing noise picture verified.\n";

	exit(0);
}

file_put_contents($file, $bytes);
echo "Wrote blowing-noise.r8.\n";
