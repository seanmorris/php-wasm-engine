<?php
declare(strict_types=1);
namespace Phonics\Ui;

use Phonics\Render\Atlas;
use Phonics\Render\BitmapFont;
use Phonics\Render\Camera;
use Phonics\Render\RectRenderer;
use Phonics\Render\SpriteRenderer;

/**
 * One shared font atlas and two instanced passes render every page of a menu.
 *
 * Responsive layout, clipping, horizontal menus, cursors, ranges, and glyph hints are converted into a small
 * set of instanced rectangle and text batches.
 */
final class MenuRenderer
{
	/** Owned font and controller-symbol atlas. */
	public Atlas $atlas;
	/**
 * Interactive row rectangles emitted during the latest render.
 *
 * @var list<array<string,mixed>> Pointer hit regions produced by the latest render.
 */
	public array $regions = [];
	/**
 * Screen rectangle of the active text editor, when present.
 *
 * @var array{float,float,float,float}|null Screen rectangle of the active editor row.
 */
	public ?array $editorRect = null;
	/**
 * Mutable menu dimensions, colors, typography, and panel style.
 *
 * Text pages also read the optional `heading`, `name` and `note` colors, falling back to `selected`, `disabled`, and
 * three quarters of `foreground`. `rowHeight` is each row's height in logical pixels, 20 or more; a taller row keeps
 * its label and value centered. Rows that edit text or numbers publish regions marked `drag`.
 *
 * @var array<string,mixed> Mutable sizing, spacing, color, and panel settings.
 */
	public array $style = [
		'scale' => 2
		, 'width' => 720
		, 'padding' => 8
		, 'align' => 'left'
		, 'foreground' => [1, 1, 1, 1]
		, 'selected' => [1, .85, .25, 1]
		, 'disabled' => [.5, .5, .5, 1]
		, 'panel' => [.025, .035, .065, .94]
		, 'highlight' => [.16, .22, .32, 1]
		, 'selection' => [.2, .35, .6, 1]
		, 'dimmer' => [0, 0, 0, .45]
		, 'rowHeight' => 20
	];
	/** Whether navigation and action hints appear below the menu. */
	public bool $showHints = true;
	/** Sprite renderer used for menu glyph and icon batches. */
	private SpriteRenderer $sprites;
	/** Rectangle renderer used for menu panels, ranges, and cursors. */
	private RectRenderer $rects;
	/** Current draw batch, row boxes, and current and next layout caches. */
	private array $batch = [], $boxes = [], $cache = [], $nextCache = [];
	private string $batchKey = '';
	/** Whether this instance has released its owned resources. */
	private bool $closed = false;
	/** Horizontal scroll offset of the active text editor. */
	private float $editScroll = 0;
	/** Text buffer active on the previous render frame. */
	private ?TextBuffer $lastEditor = null;
	/** Menu whose vertical scroll animation is active. */
	private ?Menu $scrollMenu = null;
	/** Measured row positions used by vertical scrolling. */
	private array $scrollRows = [];
	/** Current vertical offset and latest scroll integration timestamp. */
	private float $scrollOffset = 0, $scrollTime = 0;

	/**
	 * Upload a font and allocate reusable glyph and rectangle batches.
	 *
	 * @param BitmapFont $font Annotated font and themed symbol metadata.
	 * @return void Owns one atlas shared across all pages rendered by this object.
	 */
	public function __construct(
		/** Annotated font and themed symbol metadata. */
		public BitmapFont $font
	){
		$this->atlas = new Atlas($font->map);
		$this->sprites = new SpriteRenderer($this->atlas);
		$this->rects = new RectRenderer;
	}

	/**
	 * Append a colored rectangle, optionally intersecting it with a clip rectangle.
	 *
	 * @param array{float,float,float,float} $rect Rectangle in screen pixels.
	 * @param array{float,float,float,float} $color RGBA components.
	 * @param array{float,float,float,float}|null $clip Optional screen-space clipping bounds.
	 * @return void Adds only nonempty intersections to the solid-shape batch.
	 */
	private function box(array $rect, array $color, ?array $clip = null): void
	{
		if($clip)
		{
			$x = max($rect[0], $clip[0]);
			$y = max($rect[1], $clip[1]);
			$rect = [
				$x, $y, min($rect[0] + $rect[2], $clip[0] + $clip[2]) - $x
				, min($rect[1] + $rect[3], $clip[1] + $clip[3]) - $y
			];
		}

		if($rect[2] > 0 && $rect[3] > 0)
		{
			$this->boxes[] = array_merge($rect, $color);
		}
	}

	/**
	 * Return the shared nonnegative screen-space area of two rectangles.
	 *
	 * @param array{float,float,float,float} $a First [x, y, width, height] rectangle in screen pixels.
	 * @param array{float,float,float,float} $b Second [x, y, width, height] rectangle in screen pixels.
	 * @return array{float,float,float,float} Shared rectangle with nonnegative width and height.
	 */
	private function intersect(array $a, array $b): array
	{
		$x = max($a[0], $b[0]);
		$y = max($a[1], $b[1]);

		return [
			$x, $y, max(0, min($a[0] + $a[2], $b[0] + $b[2]) - $x)
			, max(0, min($a[1] + $a[3], $b[1] + $b[3]) - $y)
		];
	}

	/**
	 * Append cached glyph instances cropped to a screen rectangle without changing GL scissor.
	 *
	 * @param string $text UTF-8 text to draw.
	 * @param float $x Screen-space left origin.
	 * @param float $y Screen-space top origin.
	 * @param float $scale Output scale in screen pixels per font pixel.
	 * @param array{float,float,float,float} $color Text tint; button glyphs keep their own colors.
	 * @param array{float,float,float,float} $clip Visible screen-space bounds.
	 * @param float $wrap Maximum line width, or infinity for a horizontally clipped field.
	 * @param string $align Left, center, or right alignment within the available width.
	 * @param float|null $alignWidth Alignment width; null uses the clip's right edge minus x.
	 * @param bool $includeVerticalOverhang Keep negative bearings and descenders outside the line box.
	 * @return array Layout including uncropped caret positions relative to the text origin.
	 */
	private function text(
		string $text
		, float $x
		, float $y
		, float $scale
		, array $color
		, array $clip
		, float $wrap = INF
		, string $align = 'left'
		, ?float $alignWidth = null
		, bool $includeVerticalOverhang = false
	): array {
		$alignWidth ??= max(1, $clip[0] + $clip[2] - $x);

		$key = serialize([
			$text, $x, $y, $scale, $color, $clip, $wrap, $align, $alignWidth
			, $this->font->theme, $includeVerticalOverhang
		]);

		$cached = $this->cache[$key] ?? null;

		if(!$cached)
		{
			$layout = $this->font->layout($text, $scale, $wrap, $color, $align, $alignWidth);
			$visible = [];

			if($includeVerticalOverhang && $layout['sprites'])
			{
				$clipTop = $clip[1];
				$clipBottom = $clip[1] + $clip[3];

				foreach($layout['sprites'] as $sprite)
				{
					$clipTop = min($clipTop, $y + $sprite->y);
					$clipBottom = max($clipBottom, $y + $sprite->y + $sprite->crop[3] * $sprite->scaleY);
				}

				$clip[1] = $clipTop;
				$clip[3] = $clipBottom - $clipTop;
			}

			foreach($layout['sprites'] as $sprite)
			{
				$sprite->x += $x;
				$sprite->y += $y;
				[$u, $v, $w, $h] = $sprite->crop;
				$left = max(0, (int)ceil(($clip[0] - $sprite->x) / $sprite->scaleX));
				$top = max(0, (int)ceil(($clip[1] - $sprite->y) / $sprite->scaleY));
				$right = min($w, (int)floor(($clip[0] + $clip[2] - $sprite->x) / $sprite->scaleX));
				$bottom = min($h, (int)floor(($clip[1] + $clip[3] - $sprite->y) / $sprite->scaleY));

				if($right <= $left || $bottom <= $top)
				{
					continue;
				}

				$sprite->crop = [$u + $left, $v + $top, $right - $left, $bottom - $top];
				$sprite->x += $left * $sprite->scaleX;
				$sprite->y += $top * $sprite->scaleY;
				$visible[] = $sprite;
			}

			$cached = [$layout, $visible];
		}

		$this->nextCache[$key] = $cached;
		$this->batchKey .= $key;
		array_push($this->batch, ...$cached[1]);

		return $cached[0];
	}

	/**
	 * Render a responsive screen-space menu after the world render and before present.
	 *
	 * @param Menu $menu Open page, selection, values, and optional editing buffer.
	 * @param int $width Drawing-buffer width in pixels.
	 * @param int $height Drawing-buffer height in pixels.
	 * @param float $seconds UI time used for the caret blink, independent of simulation pause.
	 * @return void Updates pointer regions and IME bounds and submits two instanced batches.
	 */
	public function render(Menu $menu, int $width, int $height, float $seconds = 0): void
	{
		$this->regions = $this->batch = $this->boxes = $this->nextCache = [];
		$this->batchKey = '';
		$this->editorRect = null;

		if(!$menu->isOpen || $this->closed)
		{
			$this->scrollMenu = null;
			$this->scrollRows = [];

			return;
		}

		if($menu->text !== null)
		{
			$this->textPage($menu, $menu->text, $width, $height, $seconds);

			return;
		}

		$s = max(.5, min((float)$this->style['scale'], $width / 320, $height / 180));
		$pad = $this->style['padding'] * $s;
		$w = max(1, min($this->style['width'], $width - 16));
		$rowHeight = $this->rowHeight() * $s;
		$header = 24 * $s;
		// The hint line keeps a clear gap below the selected row's description, so the two never read as one block.
		$footer = ($this->showHints ? 44 : 20) * $s;
		$rows = $menu->rows();
		$visible = max(1, (int)floor(($this->room($height) - 2 * $pad - $header - $footer) / $rowHeight));
		$count = min($visible, max(1, count($rows)));
		// Rows that do not all fit scroll, with a bar beside them showing where the view is.
		$scrolls = count($rows) > $count;
		$bar = $scrolls ? 6 * $s : 0;
		$barGap = $scrolls ? 4 * $s : 0;
		$h = $pad * 2 + $header + $footer + $count * $rowHeight;
		$x = floor(($width - $w) / 2);
		$y = floor(($height - $h) / 2);
		$inner = [$x + $pad, $y + $pad, $w - 2 * $pad, $h - 2 * $pad];
		$color = $this->style['foreground'];
		$index = (int)array_search($menu->selected, array_keys($rows), true);
		$menu->scroll = max(0, min($menu->scroll, max(0, count($rows) - $count)));
		$menu->scroll = min($menu->scroll, $index);
		$menu->scroll = max($menu->scroll, $index - $count + 1);
		$scroll = $this->scroll($menu, array_keys($rows), $menu->scroll, $seconds);

		$this->box([0, 0, $width, $height], $this->style['dimmer']);
		$this->box([$x, $y, $w, $h], $this->style['panel']);

		$this->text(
			$menu->title
			, $inner[0]
			, $inner[1]
			, $s
			, $color
			, [$inner[0], $inner[1], $inner[2], $header]
			, align: $this->style['titleAlign'] ?? $this->style['align']
		);

		$rowsClip = [$inner[0], $inner[1] + $header, $inner[2], $count * $rowHeight];
		$first = (int)floor($scroll);
		$line = $rowsClip[1] - ($scroll - $first) * $rowHeight;

		$rowsClip[2] -= $bar + $barGap;

		foreach(array_slice($rows, $first, $count + 1, true) as $id => $item)
		{
			$rect = [$inner[0], $line, $rowsClip[2], $rowHeight];
			$this->row($menu, $id, $item, $rect, $rowsClip, $s, $seconds);
			$line += $rowHeight;
		}

		if($scrolls)
		{
			$track = [$inner[0] + $inner[2] - $bar, $rowsClip[1], $bar, $rowsClip[3]];
			$length = max($bar, $track[3] * $count / count($rows));
			$along = ($track[3] - $length) * max(0, min(1, $scroll / (count($rows) - $count)));
			$this->box($track, $this->style['highlight']);
			$this->box([$track[0], round($track[1] + $along), $bar, round($length)], $this->style['foreground']);
		}

		$line = $inner[1] + $header + $count * $rowHeight + 4 * $s;
		// BindingMenu pages say what a capture waits for, or what a key already does, below their rows.
		$selectedRow = $rows[$menu->selected] ?? [];
		// A row of columns says what its selected column does, or what the row is for.
		$subtext = ($selectedRow['columns'][$menu->column]['subtext'] ?? '') ?: ($selectedRow['subtext'] ?? '');
		$message = $menu->loading
			? 'Loading...'
			: ($menu->error ?? ($subtext ?: (string)($menu->value('controls-message') ?? '')));

		// Bitmap captions may be smaller than their rows, but fractional enlargement resamples the atlas before the
		// host scales the game canvas. Keep every available source pixel whole; only a sub-native viewport may shrink.
		$compactScale = $s < 1 ? $s : max(1, round($s * .75));

		$this->text(
			$message
			, $inner[0]
			, $line
			, $compactScale
			, $color
			, [$inner[0], $line, $inner[2], 16 * $s]
			, $inner[2]
			, $this->style['align']
		);

		if($this->showHints)
		{
			$reset = $this->resettable($rows[$menu->selected] ?? null) ? '   Hold ❸ Reset' : '';
			$hints = $menu->editor
				? 'ENTER / ESC Finish   CTRL+A Select all'
				: '✚ Move   ⓿ Select   ❶ Back' . $reset;

			$this->text(
				$hints
				, $inner[0]
				, $line + 24 * $s
				, $compactScale
				, $color
				, $inner
				, align: $this->style['hintAlign'] ?? $this->style['align']
			);
		}

		$this->rects->render($this->boxes, $width, $height);
		$this->sprites->render($this->batch, new Camera(0, 0, $width, $height), key: $this->batchKey);
		$this->cache = $this->nextCache;
	}

	/**
	 * Tell how tall a row is, in logical pixels: style['rowHeight'], at least the 20 its content is laid out in.
	 *
	 * @return float Row height before the screen scale.
	 */
	private function rowHeight(): float
	{
		$height = $this->style['rowHeight'] ?? 20;

		return is_int($height) || is_float($height) ? max(20., (float)$height) : 20.;
	}

	/**
	 * Tell how tall a page may be: the screen less a margin, or style['maxHeight'] when that is smaller, either a share
	 * of the screen's height (up to 1) or a height in pixels.
	 *
	 * @param int $height Drawing-buffer height in pixels.
	 * @return float The tallest the panel may be, in pixels.
	 */
	private function room(int $height): float
	{
		$limit = $this->style['maxHeight'] ?? null;
		$room = $height - 16;

		if(is_int($limit) || is_float($limit))
		{
			$room = min($room, $limit <= 1 ? $height * $limit : (float)$limit);
		}

		return max(1, $room);
	}

	/**
	 * Draw a text page in the menu panel: its lines, a scrollbar when they do not all fit, and the Back row beneath.
	 *
	 * The panel is the size a page of rows would be, and as tall as the lines need up to the room the frame has. The
	 * scrollbar is a text-mode one, a column of arrows, track and thumb, and only a page that scrolls gives up the
	 * column; it publishes `@text-up` and `@text-down` regions, and `@text` and `@text-track` regions marked `drag`.
	 *
	 * @param Menu $menu Open menu showing the page.
	 * @param TextPage $page Page to lay out and draw.
	 * @param int $width Drawing-buffer width in pixels.
	 * @param int $height Drawing-buffer height in pixels.
	 * @param float $seconds UI time, passed to the Back row.
	 * @return void Updates pointer regions and submits the rectangle and glyph batches.
	 */
	private function textPage(Menu $menu, TextPage $page, int $width, int $height, float $seconds): void
	{
		$s = max(.5, min((float)$this->style['scale'], $width / 320, $height / 180));
		$pad = $this->style['padding'] * $s;
		$w = max(1, min($this->style['width'], $width - 16));
		$rowHeight = $this->rowHeight() * $s;
		$header = 24 * $s;
		$footer = ($this->showHints ? 38 : 20) * $s;

		// Lines are the font's own line height apart; the bar is a glyph cell wide with a little air on each side.
		$pitch = $this->font->lineHeight * $s;
		$bar = 10 * $s;
		$gap = 4 * $s;
		$room = $this->room($height) - 2 * $pad - $header - $gap - $rowHeight - $footer;
		$visible = max(1, (int)floor($room / $pitch));
		$column = max(1, ($w - 2 * $pad - 2 * $s) / $s);

		$page->layout($this->font, $column, $visible, ($bar + $gap) / $s);
		$scrolls = $page->last() > 0;
		$view = min($visible, max(1, count($page->lines()))) * $pitch;
		$h = $pad * 2 + $header + $view + $gap + $rowHeight + $footer;
		$x = floor(($width - $w) / 2);
		$y = floor(($height - $h) / 2);
		$inner = [$x + $pad, $y + $pad, $w - 2 * $pad, $h - 2 * $pad];
		$top = $inner[1] + $header;

		$color = $this->style['foreground'];
		$area = [$inner[0], $top, $inner[2] - ($scrolls ? $bar + $gap : 0), $view];
		$left = $area[0] + 2 * $s;

		$colors = [
			TextPage::HEADING => $this->style['heading'] ?? $this->style['selected']
			, TextPage::NAME => $this->style['name'] ?? $this->style['disabled']
			, TextPage::TEXT => $color
			, TextPage::VALUE => $color
			, TextPage::NOTE => $this->style['note'] ?? [.75 * $color[0], .75 * $color[1], .75 * $color[2], $color[3]]
		];

		$this->box([0, 0, $width, $height], $this->style['dimmer']);
		$this->box([$x, $y, $w, $h], $this->style['panel']);

		$this->text(
			$menu->title
			, $inner[0]
			, $inner[1]
			, $s
			, $color
			, [$inner[0], $inner[1], $inner[2], $header]
			, align: $this->style['titleAlign'] ?? $this->style['align']
		);

		foreach($page->shown() as $index => $spans)
		{
			$line = $top + $index * $pitch;

			foreach($spans as $span)
			{
				$this->text($span['text'], $left + $span['x'] * $s, $line, $s, $colors[$span['kind']], $area);
			}
		}

		if($scrolls)
		{
			$this->scrollbar($menu, $page, [$inner[0] + $inner[2] - $bar, $top, $bar, $view], $area, $pitch, $s);
		}

		$rows = $menu->rows();
		$back = [$inner[0], $top + $view + $gap, $inner[2], $rowHeight];

		if(isset($rows['@back']))
		{
			$this->row($menu, '@back', $rows['@back'], $back, $back, $s, $seconds);
		}

		if($this->showHints)
		{
			// The hint line stands where a page of rows puts it, under the space its caption would take.
			$hintY = $back[1] + $rowHeight + 22 * $s;
			$hintScale = $s < 1 ? $s : max(1, round($s * .75));
			$hintAlign = $this->style['hintAlign'] ?? $this->style['align'];

			$this->text('✚ Scroll   ❶ Back', $inner[0], $hintY, $hintScale, $color, $inner, align: $hintAlign);
		}

		$this->rects->render($this->boxes, $width, $height);
		$this->sprites->render($this->batch, new Camera(0, 0, $width, $height), key: $this->batchKey);
		$this->cache = $this->nextCache;
	}

	/**
	 * Draw a text page's scrollbar and publish its regions.
	 *
	 * Arrows are pixel triangles, so the bar needs no glyphs from the game's font; each arrow's cell is the bar's width
	 * and one line tall, the track fills the rest, and the thumb is never shorter than the bar is wide.
	 *
	 * @param Menu $menu Menu whose title labels the page's region.
	 * @param TextPage $page Laid-out page.
	 * @param array{float,float,float,float} $column Scrollbar column in screen pixels.
	 * @param array{float,float,float,float} $area Rectangle of the page's lines in screen pixels.
	 * @param float $pitch Line height in screen pixels.
	 * @param float $s Menu scale in screen pixels per font pixel.
	 * @return void Appends the bar's rectangles and four regions.
	 */
	private function scrollbar(Menu $menu, TextPage $page, array $column, array $area, float $pitch, float $s): void
	{
		[$x, $y, $w, $h] = $column;
		$cell = min($pitch, $h / 2);
		$track = [$x, $y + $cell, $w, max(0, $h - 2 * $cell)];
		$thumb = $page->thumb($track[3], $w);
		$last = $page->last();

		$this->box($track, $this->style['highlight']);

		if($thumb !== null)
		{
			$this->box([$x, round($track[1] + $thumb[0]), $w, round($thumb[1])], $this->style['foreground']);
		}

		$ends = ['up' => [$y, $page->first > 0], 'down' => [$y + $h - $cell, $page->first < $last]];

		foreach($ends as $end => [$top, $on])
		{
			$color = $this->style[$on ? 'foreground' : 'disabled'];
			$middle = $top + floor(($cell - 4 * $s) / 2);

			for($row = 0; $row < 4; $row++)
			{
				$span = 2 * ($end === 'up' ? $row + 1 : 4 - $row) * $s;
				$this->box([$x + ($w - $span) / 2, $middle + $row * $s, $span, $s], $color);
			}

			$this->regions[] = [
				'id' => '@text-' . $end
				, 'label' => $end === 'up' ? 'Scroll up' : 'Scroll down'
				, 'disabled' => !$on
				, 'scroll' => $end
				, 'rect' => [$x, $top, $w, $cell]
			];
		}

		$this->regions[] = [
			'id' => '@text-track'
			, 'label' => 'Scroll position'
			, 'disabled' => true
			, 'drag' => true
			, 'scroll' => 'track'
			, 'rect' => $track
			, 'thumb' => $thumb
			, 'minimum' => $w
		];

		$this->regions[] = [
			'id' => '@text'
			, 'label' => $menu->title
			, 'disabled' => true
			, 'drag' => true
			, 'scroll' => 'view'
			, 'rect' => $area
			, 'pitch' => $pitch
		];
	}

	/**
	 * Draw one themed control hint over an existing screen-space surface.
	 *
	 * This uses the same annotated button sheet as menu footers, so characters such as `❶`
	 * resolve to Ctrl, B, Circle, or the generic button for the active font theme.
	 *
	 * @param string $hint Hint text containing ordinary and themed glyphs.
	 * @param int $width Drawing-buffer width in pixels.
	 * @param int $height Drawing-buffer height in pixels.
	 * @param array{float,float,float,float} $rect Screen-space hint bounds.
	 * @param float $scale Output scale in screen pixels per logical font pixel.
	 * @param array{float,float,float,float} $color Text tint; button artwork keeps its source color.
	 * @return void Submits one glyph batch without drawing a menu panel.
	 */
	public function renderHint(
		string $hint
		, int $width
		, int $height
		, array $rect
		, float $scale = 1
		, array $color = [1, 1, 1, 1]
	): void {
		$this->renderHints([['text' => $hint, 'rect' => $rect, 'scale' => $scale]], $width, $height, $color);
	}

	/**
	 * Tell whether holding Reset would change a row, so the hint line offers it only then.
	 *
	 * @param ?array $item The selected row, or null when nothing is selected.
	 * @return bool True for an enabled row with a declared default or its own reset callback.
	 */
	private function resettable(?array $item): bool
	{
		return $item !== null && !$item['disabled'] && (isset($item['revert']) || array_key_exists('default', $item));
	}

	/**
	 * Draw several control hints in one cached glyph batch over an existing surface.
	 *
	 * @param list<array{text:string,rect:array{float,float,float,float},scale?:float,theme?:string}> $hints Hint list:
	 * right-aligned hints, optionally overriding the font theme for individual device bindings.
	 * @param int $width Drawing-buffer width in pixels.
	 * @param int $height Drawing-buffer height in pixels.
	 * @param array{float,float,float,float} $color Text tint; button artwork keeps its source color.
	 * @return void Submits one glyph batch without drawing a menu panel.
	 */
	public function renderHints(array $hints, int $width, int $height, array $color = [1, 1, 1, 1]): void
	{
		$this->regions = $this->batch = $this->boxes = $this->nextCache = [];
		$this->batchKey = '';
		$this->editorRect = null;

		if($this->closed) return;

		$theme = $this->font->theme;

		foreach($hints as $hint)
		{
			$rect = $hint['rect'];

			if($rect[2] <= 0 || $rect[3] <= 0) continue;

			$this->font->theme = $hint['theme'] ?? $theme;

			$this->text(
				$hint['text']
				, $rect[0]
				, $rect[1]
				, $hint['scale'] ?? 1
				, $color
				, $rect
				, align: 'right'
				, alignWidth: $rect[2]
				, includeVerticalOverhang: true
			);
		}

		$this->font->theme = $theme;

		$this->sprites->render($this->batch, new Camera(0, 0, $width, $height), key: $this->batchKey);
		$this->cache = $this->nextCache;
	}

	/**
	 * Advance the displayed fractional menu viewport toward its integer navigation target.
	 *
	 * @param Menu $menu Menu whose visible row window is being animated.
	 * @param array $rows Current visible-row definitions, used to detect layout changes.
	 * @param int $target Integer row offset that must become visible.
	 * @param float $seconds Monotonic render time in seconds.
	 * @return float Fractional row offset after immediate jumps or eased single-row movement.
	 */
	private function scroll(Menu $menu, array $rows, int $target, float $seconds): float
	{
		if($this->scrollMenu !== $menu || $this->scrollRows !== $rows || $seconds <= $this->scrollTime)
		{
			$this->scrollMenu = $menu;
			$this->scrollRows = $rows;
			$this->scrollOffset = $target;
			$this->scrollTime = $seconds;

			return $this->scrollOffset;
		}

		$elapsed = min(.05, $seconds - $this->scrollTime);
		$this->scrollTime = $seconds;

		// Page/Home/End jumps should reveal their selected destination immediately. Normal single-row
		// navigation retains the animated viewport motion below.
		if(abs($target - $this->scrollOffset) > 1)
		{
			$this->scrollOffset = $target;

			return $this->scrollOffset;
		}

		$this->scrollOffset = Easing::snappy($this->scrollOffset, $target, $elapsed);

		return $this->scrollOffset;
	}

	/**
	 * Lay out one row with a label, value, optional slider, and editable text selection.
	 *
	 * @param Menu $menu Owner of the row and any active text buffer.
	 * @param string $id Stable row ID used for hit testing.
	 * @param array<string,mixed> $item Resolved visible item metadata.
	 * @param array{float,float,float,float} $rect Row rectangle before viewport clipping.
	 * @param array{float,float,float,float} $rowsClip Visible scrolling row viewport.
	 * @param float $scale Screen scale for font metrics and padding.
	 * @param float $seconds Unpaused UI time for caret animation.
	 * @return void Appends row geometry and one pointer region.
	 */
	private function row(
		Menu $menu
		, string $id
		, array $item
		, array $rect
		, array $rowsClip
		, float $scale
		, float $seconds
	): void {
		[$x, $y, $w, $h] = $rect;
		$visible = $this->intersect($rect, $rowsClip);

		if($visible[2] <= 0 || $visible[3] <= 0)
		{
			return;
		}

		$selected = $menu->selected === $id;

		if(isset($item['columns']))
		{
			$this->columns($menu, $id, $item, $rect, $rowsClip, $visible, $scale);

			return;
		}

		// A BindingMenu row shows what plays its action now, as a read-only value.
		$bound = isset($item['bindingDevice']) && (string)($item['value'] ?? '') !== '';
		$type = $item['input'] ?? ($bound ? 'output' : '');
		$color = $this->style[$item['disabled'] ? 'disabled' : ($selected ? 'selected' : 'foreground')];

		if($selected)
		{
			$this->box($rect, $this->style['highlight'], $rowsClip);
		}

		// A row taller than the 20 pixels its content is laid out in keeps that content centered.
		$y += ($h - 20 * $scale) / 2;
		$h = 20 * $scale;
		$labelWidth = $type !== '' ? $w * .49 : $w;
		$align = $item['align'] ?? $this->style['align'];
		$labelClip = $this->intersect([$x, $y, $labelWidth, $h], $rowsClip);

		if($labelClip[2] > 0 && $labelClip[3] > 0)
		{
			$this->text(
				($selected ? '> ' : '  ') . $item['label']
				, $x + 2 * $scale
				, $y + 4 * $scale
				, $scale
				, $color
				, $labelClip
				, align: $align
			);
		}

		$region = [
			'id' => $id
			, 'label' => (string)$item['label']
			, 'disabled' => (bool)$item['disabled']
			, 'rect' => $visible
		];

		// Fields and sliders take presses and drags on the canvas, for the caret, the selection and the knob.
		if(in_array($type, ['string', 'number'], true))
		{
			$region['drag'] = true;
		}

		if($type !== '')
		{
			$valueAlign = $item['valueAlign'] ?? $this->style['valueAlign'] ?? $align;
			$field = [$x + $w * .52, $y, $w * .48 - 4 * $scale, $h];
			$value = $type === 'boolean' ? ($item['value'] ? 'ON' : 'OFF') : (string)$item['value'];
			$isEditing = $selected && $menu->editor;

			if(($item['subType'] ?? '') === 'range' && isset($item['min'], $item['max'])
				&& !$isEditing && $item['max'] > $item['min']
			){
				$track = $field[2] * .6;

				$ratio = max(0, min(1, ($item['value'] - $item['min']) / ($item['max'] - $item['min'])));

				$this->box([$field[0], $y + 9 * $scale, $track, 2 * $scale], $this->style['disabled'], $rowsClip);

				$this->box(
					[
						$field[0] + $track * $ratio - 2 * $scale, $y + 5 * $scale, 4 * $scale
						, 10 * $scale
					]
					, $color
					, $rowsClip
				);

				$region['slider'] = [$field[0], $track];
				$field[0] += $track + 6 * $scale;
				$field[2] -= $track + 6 * $scale;
			}

			$clip = $this->intersect($field, $rowsClip);

			if($clip[2] > 0 && $clip[3] > 0 && $isEditing)
			{
				$region['carets'] = $this->field($menu->editor, $clip, $scale, $color, $seconds, $valueAlign);
				$this->editorRect = array_map('intval', $clip);
			}
			elseif($clip[2] > 0 && $clip[3] > 0)
			{
				$layout = $this->text(
					$value
					, $clip[0]
					, $y + 4 * $scale
					, $scale
					, $color
					, $clip
					, align: $valueAlign
					, alignWidth: max(1, $clip[2] - 2 * $scale)
				);

				$region['carets'] = [];

				foreach($layout['positions'] as $position)
				{
					$region['carets'][] = $clip[0] + $position[0];
				}
			}
			else
			{
				$region['carets'] = [];
			}
		}

		$this->regions[] = $region;
	}

	/**
	 * Lay out a row of columns: its label, if it has one, then its columns side by side.
	 *
	 * A column shows its glyph when it has one, and otherwise its label. With a row label the columns stand
	 * in the value half of the row, aligned by the row's `valueAlign` (right by default); without one they spread from
	 * the row's alignment across its whole width. The selected column of the selected row is backed in the selection
	 * color. Each column publishes its own region, carrying the row's ID as `row`.
	 *
	 * @param Menu $menu Owner of the selection.
	 * @param string $id The row's ID.
	 * @param array<string,mixed> $item The row, as Menu::rows() resolves it.
	 * @param array{float,float,float,float} $rect Row rectangle before viewport clipping.
	 * @param array{float,float,float,float} $rowsClip Visible scrolling row viewport.
	 * @param array{float,float,float,float} $visible The row's visible part.
	 * @param float $scale Screen scale for font metrics and padding.
	 * @return void Appends the row's geometry and a region for each column.
	 */
	private function columns(
		Menu $menu
		, string $id
		, array $item
		, array $rect
		, array $rowsClip
		, array $visible
		, float $scale
	): void {
		[$x, $y, $w, $h] = $rect;
		$selected = $menu->selected === $id;
		$align = $item['align'] ?? $this->style['align'];
		$label = (string)$item['label'];

		if($selected)
		{
			$this->box($rect, $this->style['highlight'], $rowsClip);
		}

		$y += ($h - 20 * $scale) / 2;
		$h = 20 * $scale;

		if($label !== '')
		{
			$labelClip = $this->intersect([$x, $y, $w * .49, $h], $rowsClip);
			$color = $this->style[$item['disabled'] ? 'disabled' : ($selected ? 'selected' : 'foreground')];

			if($labelClip[2] > 0 && $labelClip[3] > 0)
			{
				$this->text(
					($selected ? '> ' : '  ') . $label
					, $x + 2 * $scale
					, $y + 4 * $scale
					, $scale
					, $color
					, $labelClip
					, align: $align
				);
			}
		}

		$area = $label !== '' ? [$x + $w * .52, $w * .48 - 4 * $scale] : [$x + 2 * $scale, $w - 4 * $scale];
		$cellAlign = $label !== '' ? ($item['valueAlign'] ?? $this->style['valueAlign'] ?? 'right') : $align;
		$cells = [];

		foreach($item['columns'] as $column => $definition)
		{
			$shown = ($definition['glyph'] ?? '') !== '' ? $definition['glyph'] : (string)$definition['label'];
			$width = max(20 * $scale, $this->font->layout($shown, $scale)['width'] + 12 * $scale);
			$cells[$column] = [$definition, $shown, $width];
		}

		$total = array_sum(array_column($cells, 2));
		$left = match($cellAlign)
		{
			'right' => $area[0] + $area[1] - $total,
			'center' => $area[0] + ($area[1] - $total) / 2,
			default => $area[0],
		};

		foreach($cells as $column => [$definition, $shown, $width])
		{
			$cell = [round($left), $y + 2 * $scale, round($width), $h - 4 * $scale];
			$left += $width;
			$chosen = $selected && $menu->column === $column;
			$color = $this->style[$definition['disabled'] ? 'disabled' : ($chosen ? 'selected' : 'foreground')];

			if($chosen)
			{
				$this->box($cell, $this->style['selection'], $rowsClip);
			}

			$this->text(
				$shown
				, $cell[0]
				, $y + 4 * $scale
				, $scale
				, $color
				, $this->intersect($cell, $rowsClip)
				, align: 'center'
				, alignWidth: $cell[2]
			);

			$region = $this->intersect($cell, $rowsClip);

			if($region[2] > 0 && $region[3] > 0)
			{
				$this->regions[] = [
					'id' => $column
					, 'row' => $id
					, 'label' => (string)$definition['label']
					, 'disabled' => (bool)$definition['disabled']
					, 'rect' => $region
				];
			}
		}
	}

	/**
	 * Draw a horizontally scrolling field, selection, composition, and blinking caret.
	 *
	 * @param TextBuffer $editor Committed value and uncommitted IME preview.
	 * @param array{float,float,float,float} $clip Field bounds in output pixels.
	 * @param float $scale Font scale for the field.
	 * @param array{float,float,float,float} $color Field glyph tint.
	 * @param float $seconds UI elapsed time for caret blinking.
	 * @param string $align Horizontal alignment applied to text, carets, and selection.
	 * @return list<float> Screen X coordinates of committed-text caret positions.
	 */
	private function field(
		TextBuffer $editor
		, array $clip
		, float $scale
		, array $color
		, float $seconds
		, string $align
	): array {
		if($this->lastEditor !== $editor)
		{
			$this->lastEditor = $editor;
			$this->editScroll = 0;
		}

		$alignWidth = max(1, $clip[2] - 2 * $scale);
		$base = $this->font->layout($editor->text, $scale, align: $align, alignWidth: $alignWidth);
		[$start, $end] = $editor->selection();
		$text = $editor->text;
		$layout = $base;
		$selectionStart = $start;
		$selectionEnd = $end;
		$caretIndex = $editor->caret;
		$composing = $editor->composition !== '';

		if($composing)
		{
			$chars = BitmapFont::characters($text);
			$preedit = BitmapFont::characters($editor->composition);
			array_splice($chars, $start, $end - $start, $preedit);
			$text = implode('', $chars);
			$layout = $this->font->layout($text, $scale, align: $align, alignWidth: $alignWidth);
			$selectionStart = $start + $editor->compositionStart;
			$selectionEnd = $selectionStart + $editor->compositionLength;
			$caretIndex = $selectionEnd;
		}

		$caret = $layout['positions'][$caretIndex][0];
		$this->editScroll = max(0, min($this->editScroll, $layout['width'] - $alignWidth, $caret));
		$this->editScroll = max($this->editScroll, $caret - $clip[2] + 2 * $scale);
		$x = $clip[0] - $this->editScroll;
		$y = $clip[1] + 4 * $scale;
		$selectionX = $layout['positions'][$selectionStart][0];
		$selectionWidth = $layout['positions'][$selectionEnd][0] - $selectionX;

		$this->box([$x + $selectionX, $y, $selectionWidth, 12 * $scale], $this->style['selection'], $clip);

		if($composing)
		{
			$left = $layout['positions'][$start][0];
			$length = $layout['positions'][$start + count($preedit)][0] - $left;

			$this->box([$x + $left, $y + 13 * $scale, $length, $scale], $color, $clip);
		}

		$this->text($text, $x, $y, $scale, $color, $clip, align: $align, alignWidth: $alignWidth);

		if(fmod($seconds, 1) < .55)
		{
			$this->box([$x + $caret, $y, $scale, 12 * $scale], $color, $clip);
		}

		$positions = [];

		foreach($base['positions'] as $position)
		{
			$positions[] = $x + $position[0];
		}

		return $positions;
	}

	/**
	 * Rebuild the font atlas and both batches after graphics recovery.
	 *
	 * @return void Preserves menu state and cached CPU layout while replacing GPU resources.
	 */
	public function restore(): void
	{
		if($this->closed)
		{
			return;
		}

		$this->atlas->restore();
		$this->sprites->restore();
		$this->rects->restore();
	}

	/**
	 * Release all UI graphics owned by this renderer.
	 *
	 * @return void Closes borrowers before their atlas and drops retained text buffers.
	 */
	public function close(): void
	{
		if($this->closed)
		{
			return;
		}

		$this->closed = true;
		$this->sprites->close();
		$this->rects->close();
		$this->atlas->close();
		$this->cache = $this->nextCache = $this->batch = $this->regions = [];
		$this->lastEditor = null;
	}
}
