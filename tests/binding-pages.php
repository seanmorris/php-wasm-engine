<?php
declare(strict_types=1);

use Phonics\Input\Bindings;
use Phonics\Input\InputCode;
use Phonics\Input\Key;
use Phonics\Input\Pad;
use Phonics\Input\Source;
use Phonics\Ui\BindingMenu;

test('binding pages list a row only on the devices it names, and the pause row can change or go', function() {
	$key = new Source(Source::KEY, ord('w'));
	$stick = new Source(Source::PAD_AXIS, Pad::LEFT_Y, -1);

	$bindings = new Bindings([
		InputCode::GAME_START => [1 => [$key]]
		, InputCode::GAME_START + 1 => [1 => [$stick]]
		, InputCode::GAME_START + 2 => [
			1 => [new Source(Source::KEY, ord('f')), new Source(Source::PAD_BUTTON, Pad::A)]
		]
	]);

	$rows = [
		'forward' => [InputCode::GAME_START, 1, 'Forward', [Source::KEYBOARD]]
		, 'stick' => [InputCode::GAME_START + 1, 1, 'Stick forward', [Source::CONTROLLER]]
		, 'fire' => [InputCode::GAME_START + 2, 1, 'Fire']
	];

	$noop = static fn(mixed ...$arguments): null => null;
	$menu = new BindingMenu($bindings, $rows, $noop, $noop, pauseHint: 'Pause: Escape / Start');
	$root = ($menu->item()['children'])();
	$keyboard = array_keys(($root['keyboard']['children'])());
	$controller = array_keys(($root['controller']['children'])());
	check(array_values(array_intersect(['forward', 'stick', 'fire'], $keyboard)) === ['forward', 'fire']);
	check(array_values(array_intersect(['forward', 'stick', 'fire'], $controller)) === ['stick', 'fire']);
	check($root['pause-hint']['label'] === 'Pause: Escape / Start');

	$plain = new BindingMenu($bindings, $rows, $noop, $noop, pauseHint: '');
	check(!isset(($plain->item()['children'])()['pause-hint']));
	check(isset((new BindingMenu($bindings, $rows, $noop, $noop))->item()['children']()['pause-hint']));
});

test('keys outside the letters and arrows have readable names', function() {

	$name = static fn(int $code): string => (new Source(Source::KEY, $code))->label();
	$names = [
		Key::RIGHT_SHIFT => 'Right Shift'
		, Key::HOME => 'Home'
		, Key::PAGE_DOWN => 'Page Down'
		, Key::DELETE => 'Delete'
		, Key::LEFT_ALT => 'Left Alt'
		, Key::CAPS_LOCK => 'Caps Lock'
		, Key::F1 => 'F1'
		, Key::F1 + 11 => 'F12'
		, Key::F1 + 12 => 'Key ' . (Key::F1 + 12)
		, Key::KEYPAD_1 => 'Keypad 1'
		, Key::KEYPAD_1 + 8 => 'Keypad 9'
		, Key::KEYPAD_1 + 9 => 'Keypad 0'
	];

	foreach($names as $code => $label)
	{
		check($name($code) === $label, "Key $code is named $label");
	}

	check($name(ord('g')) === 'G');
});

test('a menu page can be limited to a share of the screen or a height in pixels', function() {
	$renderer = (new ReflectionClass(Phonics\Ui\MenuRenderer::class))->newInstanceWithoutConstructor();
	$renderer->style = ['scale' => 2];
	$room = Closure::bind(fn(int $height): float => $this->room($height), $renderer, Phonics\Ui\MenuRenderer::class);
	near($room(720), 704);
	$renderer->style['maxHeight'] = .5;
	near($room(720), 360);
	$renderer->style['maxHeight'] = 300;
	near($room(720), 300);
	$renderer->style['maxHeight'] = 900;
	near($room(720), 704);
});
