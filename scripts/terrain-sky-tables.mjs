// Work out what sunlight does in a raindrop and in an ice crystal, and store it as the table the terrain package's
// sky shaders look up: packages/terrain-phonics/textures/sky-optics.rgba8, 1024 columns by 3 rows of RGBA bytes.
//
// Row 0: the main rainbow. Row 1: the second rainbow. Both run from 20 to 62 degrees from the point opposite the sun.
// Row 2: the halo round the sun, from 0 to 50 degrees from the sun.
// Every value is stored as a square root, which keeps the faint light smooth in eight bits.
//
// Usage: node scripts/terrain-sky-tables.mjs [--check]
import fs from 'node:fs';
import {fileURLToPath} from 'node:url';

const target = fileURLToPath(new URL('../packages/terrain-phonics/textures/sky-optics.rgba8', import.meta.url));
const COLUMNS = 1024, FINE = 4, BINS = COLUMNS * FINE;

const lobe = (x, middle, below, above) => Math.exp(-.5 * ((x - middle) / (x < middle ? below : above)) ** 2);

// How the eye's three kinds of cone answer one wavelength, as linear red, green and blue (Wyman's fit to the CIE
// curves).

const wavelengthColor = nm => {
	const X = 1.056 * lobe(nm, 599.8, 37.9, 31) + .362 * lobe(nm, 442, 16, 26.7) - .065 * lobe(nm, 501.1, 20.4, 26.2);
	const Y = .821 * lobe(nm, 568.8, 46.9, 40.5) + .286 * lobe(nm, 530.9, 16.3, 31.1);
	const Z = 1.217 * lobe(nm, 437, 11.8, 36) + .681 * lobe(nm, 459, 26, 13.8);

	return [3.2406 * X - 1.5372 * Y - .4986 * Z, -.9689 * X + 1.8758 * Y + .0415 * Z, .0557 * X - .204 * Y + 1.057 * Z];
};

// Blur a row of fine bins down to the table's columns with a bell curve `sigma` bins wide.

const blur = (row, sigma) => {
	const reach = Math.ceil(sigma * 3);
	const kernel = Array.from({length: 2 * reach + 1}, (_, k) => Math.exp(-.5 * ((k - reach) / sigma) ** 2));
	const total = kernel.reduce((a, b) => a + b, 0);
	const out = new Float64Array(COLUMNS * 3);

	for(let x = 0; x < COLUMNS; x++)
	for(let ch = 0; ch < 3; ch++)
	{
		let sum = 0;

		for(let k = -reach; k <= reach; k++)
		sum += kernel[k + reach] * row[Math.min(BINS - 1, Math.max(0, x * FINE + 2 + k)) * 3 + ch];

		out[x * 3 + ch] = Math.max(0, sum / total);
	}

	return out;
};

const bytes = new Uint8Array(COLUMNS * 3 * 4);

const store = (y, row, peak, fade) => {
	for(let x = 0; x < COLUMNS; x++)
	{
		for(let ch = 0; ch < 3; ch++)
		bytes[(y * COLUMNS + x) * 4 + ch] = Math.round(255 * Math.sqrt(Math.min(1, row[x * 3 + ch] / peak * fade(x))));

		bytes[(y * COLUMNS + x) * 4 + 3] = 255;
	}
};

// The rainbows. Water bends blue more than red: 1.343 at 400 nanometers, 1.330 at 700. Each color's bow is
// brightest right at its own angle and falls away on the side its light spills to: inward for the main bow, outward
// for the second.
{
	const from = 20, span = 42;
	const rows = [new Float64Array(BINS * 3), new Float64Array(BINS * 3)];

	for(let nm = 400; nm <= 700; nm += 5)
	{
		const n = 1.31848 + 6.662 / (nm - 129.2), color = wavelengthColor(nm);
		const i1 = Math.acos(Math.sqrt((n * n - 1) / 3));
		const first = (4 * Math.asin(Math.sin(i1) / n) - 2 * i1) * 180 / Math.PI;
		const i2 = Math.acos(Math.sqrt((n * n - 1) / 8));
		const second = (Math.PI + 2 * i2 - 6 * Math.asin(Math.sin(i2) / n)) * 180 / Math.PI;

		for(let k = 0; k < BINS; k++)
		{
			const angle = from + (k + .5) * span / BINS;

			if(angle <= first)
			{
				const w = 1 / Math.sqrt(first - angle + .05);

				for(let ch = 0; ch < 3; ch++) rows[0][k * 3 + ch] += w * color[ch];
			}

			if(angle >= second)
			{
				const w = .43 / Math.sqrt(angle - second + .05);

				for(let ch = 0; ch < 3; ch++) rows[1][k * 3 + ch] += w * color[ch];
			}
		}
	}

	// The sun is half a degree wide, and drops of ordinary size smear each color a little further.
	const blurred = rows.map(row => blur(row, Math.hypot(.22, .32) / (span / BINS)));
	let peak = 0;

	for(const value of blurred[0]) peak = Math.max(peak, value);

	// The spilled light dies away toward the ends of the table instead of stopping at an edge.

	const angleAt = x => from + (x + .5) * span / COLUMNS;

	store(0, blurred[0], peak, x => Math.min(1, Math.max(0, (angleAt(x) - 21) / 12)) ** 1.5);
	store(1, blurred[1], peak, x => Math.min(1, Math.max(0, (61.5 - angleAt(x)) / 7)));
}

// The halo. Light enters one side face of a six-sided ice crystal and leaves by the next but one, which makes a 60
// degree prism. Every angle the light can arrive at is tried, for each color, and the angles it leaves at are
// counted up. No light is turned by less than about 22 degrees, most is turned by just that much, and the rest by
// more.
{
	const span = 50, apex = Math.PI / 3, TRIES = 60000;
	const row = new Float64Array(BINS * 3);
	// How much ice bends each color: most for violet, least for red.
	const bending = [[400, 1.3194]
		, [450, 1.3157]
		, [500, 1.313]
		, [550, 1.311]
		, [600, 1.3094]
		, [650, 1.308]
		, [700
			, 1.3069
		]
	];

	const ice = nm => {
		const at = Math.min(bending.length - 2, Math.floor((nm - 400) / 50));
		const [a, low] = bending[at], [b, high] = bending[at + 1];

		return low + (high - low) * (nm - a) / (b - a);
	};

	for(let nm = 400; nm <= 700; nm += 10)
	{
		const n = ice(nm), color = wavelengthColor(nm);

		for(let k = 0; k < TRIES; k++)
		{
			const arriving = (k + .5) / TRIES * Math.PI / 2;
			const inside = apex - Math.asin(Math.sin(arriving) / n), leaving = n * Math.sin(inside);

			// Too steep inside, and the light cannot get out of the second face.
			if(inside <= 0 || leaving >= 1) continue;

			const bin = Math.floor((arriving + Math.asin(leaving) - apex) * 180 / Math.PI / span * BINS);

			if(bin < 0 || bin >= BINS) continue;

			// A face seen at a slant catches less light.
			for(let ch = 0; ch < 3; ch++) row[bin * 3 + ch] += Math.cos(arriving) * color[ch];
		}
	}

	// The sun is half a degree wide, and crystals that are less than perfect smear each color further.
	const blurred = blur(row, Math.hypot(.25, .45) / (span / BINS));
	let peak = 0;

	for(const value of blurred) peak = Math.max(peak, value);

	store(2, blurred, peak, x => Math.min(1, (COLUMNS - x) / 80));
}

if(process.argv.includes('--check'))
{
	if(!fs.existsSync(target) || !Buffer.from(bytes).equals(fs.readFileSync(target)))
	{
		console.error(
			'packages/terrain-phonics/textures/sky-optics.rgba8 is out of date: run scripts/terrain-sky-tables.mjs'
		);

		process.exit(1);
	}

	console.log('Sky optics table verified.');
}
else
{
	fs.writeFileSync(target, bytes);
	console.log(`Sky optics table written (${bytes.length} bytes).`);
}
