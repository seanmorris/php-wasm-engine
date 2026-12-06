<?php
declare(strict_types=1);
namespace Phonics\Input;

/**
 * SDL key symbols available to binding definitions even in hosts without SDL loaded.
 *
 * These constants keep serialized keyboard bindings stable and testable without requiring SDL functions to
 * exist when the class is loaded.
 */
final class Key
{
	/** Enter key symbol. */
	public const ENTER = 13;

	/** Escape key symbol. */
	public const ESCAPE = 27;

	/** Space key symbol. */
	public const SPACE = 32;

	/** Tab key symbol. */
	public const TAB = 9;

	/** Backspace key symbol. */
	public const BACKSPACE = 8;

	/** Left arrow key symbol. */
	public const LEFT = 1073741904;

	/** Right arrow key symbol. */
	public const RIGHT = 1073741903;

	/** Up arrow key symbol. */
	public const UP = 1073741906;

	/** Down arrow key symbol. */
	public const DOWN = 1073741905;

	/** Left Control key symbol. */
	public const LEFT_CTRL = 1073742048;

	/** Right Control key symbol. */
	public const RIGHT_CTRL = 1073742052;

	/** Left Shift key symbol. */
	public const LEFT_SHIFT = 1073742049;

	/** Numeric keypad Enter key symbol. */
	public const KEYPAD_ENTER = 1073741912;

	/** Right Shift key symbol. */
	public const RIGHT_SHIFT = 1073742053;

	/** Left Alt key symbol. */
	public const LEFT_ALT = 1073742050;

	/** Right Alt key symbol. */
	public const RIGHT_ALT = 1073742054;

	/** Caps Lock key symbol. */
	public const CAPS_LOCK = 1073741881;

	/** Insert key symbol. */
	public const INSERT = 1073741897;

	/** Home key symbol. */
	public const HOME = 1073741898;

	/** Page Up key symbol. */
	public const PAGE_UP = 1073741899;

	/** Delete key symbol. */
	public const DELETE = 127;

	/** End key symbol. */
	public const END = 1073741901;

	/** Page Down key symbol. */
	public const PAGE_DOWN = 1073741902;

	/** F1 key symbol. F2 through F12 follow it in order. */
	public const F1 = 1073741882;

	/** Numeric keypad 1 key symbol. Keypad 2 through 9 follow it in order, then keypad 0. */
	public const KEYPAD_1 = 1073741913;
}
