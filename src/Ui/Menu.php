<?php
declare(strict_types=1);
namespace Phonics\Ui;

/**
 * Declarative menu state and live bindings, usable without SDL or a renderer.
 *
 * Pages and rows describe navigation, actions, ranges, choices, live labels, and callbacks while the model
 * owns focus, editing, scrolling, and submenu history.
 *
 * A row may hold a row of columns: `columns` lists items laid out side by side, each with its own ID, label, callback,
 * and optional `glyph`, `hidden`, `disabled`, `subtext`, and `get`. A column with a glyph shows it, a symbol from the
 * menu's font, in place of its label; the label still names it for pointers and screen readers.
 *
 * `focus` says how the columns are reached. With Menu::CHILDREN, the default, the row is one stop: moving along the
 * page selects the whole row, and moving across it changes which of its columns is selected. With Menu::INLINE every
 * column is a stop of its own, reached one after another along the page as rows are, and moving across the row steps
 * between its neighbors. A row's `label`, and a column's `label` and `glyph`, may be callables that return the text
 * each time the page is read.
 */
final class Menu
{
	/** Stack rows from top to bottom and use vertical input for selection. */
	public const VERTICAL = 'vertical';
	/** Stack rows from left to right and use horizontal input for selection. */
	public const HORIZONTAL = 'horizontal';
	/** A row of columns that is one stop: moving across it changes which column is selected. */
	public const CHILDREN = 'children';
	/** A row of columns whose columns are each a stop, in order along the page. */
	public const INLINE = 'inline';
	/** Whether the menu currently accepts navigation and activation input. */
	public bool $isOpen = false;
	/** Stable ID of the selected visible row, or null when none are visible. */
	public ?string $selected = null;
	/** Stable ID of the selected column in a row of columns, or null on any other row. */
	public ?string $column = null;
	/** Active text/numeric editing buffer, or null outside edit mode. */
	public ?TextBuffer $editor = null;
	/** First visible row index retained independently for each submenu. */
	public int $scroll = 0;
	/** Selection axis for the current page. */
	public string $orientation = self::VERTICAL;
	/** Whether an asynchronous row action currently blocks menu input. */
	public bool $loading = false;
	/** User-facing asynchronous action failure, cleared by later navigation or activation. */
	public ?string $error = null;
	/** Text page in view, or null on a page of rows; a text page's only row is the generated Back. */
	public ?TextPage $text = null;
	/** Current menu rows and parent-page navigation stack. */
	private array $items = [], $stack = [];
	/** The column last selected in each row of columns on this page, so returning to the row returns to it. */
	private array $columnOf = [];
	/** Optional callback that lazily populates the current menu page. */
	private $loader = null;

	/**
	 * Define the root page using stable IDs and item metadata.
	 *
	 * @param array<string,array<string,mixed>> $items Ordered definitions keyed by stable IDs.
	 * @param string $title Root heading rendered above the rows.
	 * @return void Initializes a closed menu and validates the root definitions.
	 */
	public function __construct(
		array $items = []
		, /** Root heading rendered above the rows. */
		public string $title = 'Menu'
	){
		$this->setItems($items);
	}

	/**
	 * Replace the current page while preserving its selected ID when possible.
	 *
	 * @param array<string,array<string,mixed>> $items Ordered item definitions; IDs beginning
	 * with @ are reserved for generated navigation rows.
	 * @return void Installs valid definitions and selects the first visible row if necessary.
	 */
	public function setItems(array $items): void
	{
		foreach($items as $id => $item)
		{
			if(!is_string($id) || $id === '' || $id[0] === '@' || !is_array($item))
			{
				throw new \InvalidArgumentException('Menu items require stable string IDs without @');
			}

			$type = $item['input'] ?? '';

			if(!in_array($type, ['', 'string', 'number', 'select', 'boolean', 'output'], true))
			{
				throw new \InvalidArgumentException("Unknown menu input: $type");
			}

			foreach(['align', 'valueAlign'] as $key)
			{
				if(isset($item[$key]) && !in_array($item[$key], ['left', 'center', 'right'], true))
				{
					throw new \InvalidArgumentException('Alignment must be left, center, or right');
				}
			}

			if(isset($item['text']))
			{
				if(isset($item['children']) || $type !== '')
				{
					throw new \InvalidArgumentException('A text page row cannot also edit a value or hold a submenu');
				}

				if(is_array($item['text']))
				{
					$item['text'] = new TextPage($item['text']);
					$items[$id]['text'] = $item['text'];
				}

				if(!$item['text'] instanceof TextPage)
				{
					throw new \InvalidArgumentException('Menu text must be a list of text blocks or a TextPage');
				}
			}

			if(isset($item['columns']))
			{
				$this->checkColumns($id, $item, $items);
			}

			if(isset($item['orientation'])
				&& !in_array($item['orientation'], [self::VERTICAL, self::HORIZONTAL], true)
			){
				throw new \InvalidArgumentException('Menu orientation must be vertical or horizontal');
			}

			if($type === 'number')
			{
				foreach(['min', 'max', 'step'] as $key)
				{
					if(isset($item[$key]) && (!is_numeric($item[$key]) || !is_finite((float)$item[$key])))
					{
						throw new \InvalidArgumentException('Numeric menu bounds and steps must be finite');
					}
				}

				if(($item['step'] ?? 1) <= 0 || ($item['min'] ?? -INF) > ($item['max'] ?? INF))
				{
					throw new \InvalidArgumentException('Numeric menu bounds or step are invalid');
				}
			}

			$items[$id]['label'] = $item['label'] ?? $id;
			$items[$id]['value'] = $item['value'] ?? $item['default'] ?? match($type)
			{
				'boolean' => false, 'number' => $item['min'] ?? 0,
				'select' => $item['options'][0] ?? null, default => ''
			};
		}

		$this->finishEdit();
		$this->items = $items;
		$this->columnOf = array_intersect_key($this->columnOf, $items);
		$this->refresh();
	}

	/**
	 * Check a row of columns: a list of plain action items with IDs unique on the page.
	 *
	 * @param string $id The row's ID.
	 * @param array<string,mixed> $item The row's definition.
	 * @param array<string,array<string,mixed>> $items Every row on the page, whose IDs the columns must not reuse.
	 * @return void Throws on a definition the menu cannot navigate.
	 */
	private function checkColumns(string $id, array $item, array $items): void
	{
		if(!is_array($item['columns']) || !$item['columns'])
		{
			throw new \InvalidArgumentException('A row of columns needs at least one column');
		}

		$acts = isset($item['children']) || isset($item['text']) || isset($item['callback']);

		if($acts || ($item['input'] ?? '') !== '')
		{
			throw new \InvalidArgumentException('A row of columns acts through its columns, not as a row');
		}

		if(!in_array($item['focus'] ?? self::CHILDREN, [self::CHILDREN, self::INLINE], true))
		{
			throw new \InvalidArgumentException('A row of columns is focused as children or inline');
		}

		foreach($item['columns'] as $column => $definition)
		{
			if(!is_string($column) || $column === '' || $column[0] === '@' || !is_array($definition))
			{
				throw new \InvalidArgumentException('Menu columns require stable string IDs without @');
			}

			if(isset($items[$column]) || $column === $id)
			{
				throw new \InvalidArgumentException("Menu column $column reuses a row's ID");
			}

			foreach($items as $other => $row)
			{
				if($other !== $id && isset($row['columns'][$column]))
				{
					throw new \InvalidArgumentException("Menu column $column appears in two rows");
				}
			}

			if(isset($definition['columns']) || isset($definition['children']) || isset($definition['text'])
				|| ($definition['input'] ?? '') !== ''
			){
				throw new \InvalidArgumentException('A menu column is an action');
			}
		}
	}

	/**
	 * Resolve a value that may be given as a callable read each time the page is.
	 *
	 * @param mixed $value Plain value, or a callable returning one.
	 * @return mixed The value.
	 */
	private function live(mixed $value): mixed
	{
		return $value instanceof \Closure ? $value() : $value;
	}

	/**
	 * The stops along the page, in order: one for each row, or one for each column of an inline row of columns.
	 *
	 * @param array<string,array<string,mixed>> $rows Rows as rows() resolves them.
	 * @return list<array{string,?string}> Pairs of a row ID and a column ID, which is null for the row as a whole.
	 */
	private function stops(array $rows): array
	{
		$stops = [];

		foreach($rows as $id => $row)
		{
			if(isset($row['columns']) && ($row['focus'] ?? self::CHILDREN) === self::INLINE)
			{
				foreach($row['columns'] as $column => $_)
				{
					$stops[] = [$id, $column];
				}

				continue;
			}

			$stops[] = [$id, null];
		}

		return $stops;
	}

	/**
	 * Settle the column selection for the selected row: the one chosen before, else its first enabled column.
	 *
	 * @param array<string,array<string,mixed>> $rows Rows as rows() resolves them.
	 * @return void Leaves no column selected on a row without columns.
	 */
	private function settleColumn(array $rows): void
	{
		$columns = $rows[$this->selected]['columns'] ?? null;

		if(!$columns)
		{
			$this->column = null;

			return;
		}

		if($this->column !== null && isset($columns[$this->column]))
		{
			$this->columnOf[$this->selected] = $this->column;

			return;
		}

		$this->column = null;
		$remembered = $this->columnOf[$this->selected] ?? null;

		if($remembered !== null && isset($columns[$remembered]))
		{
			$this->column = $remembered;
		}
		else
		{
			foreach($columns as $column => $definition)
			{
				if(!$definition['disabled'])
				{
					$this->column = $column;
					break;
				}
			}

			$this->column ??= array_key_first($columns);
		}

		$this->columnOf[$this->selected] = $this->column;
	}

	/**
	 * Find a visible row or column by its ID.
	 *
	 * @param string $id A row's or a column's ID.
	 * @return array<string,mixed>|null The resolved definition, with `row` naming the row a column belongs to.
	 */
	public function item(string $id): ?array
	{
		$rows = $this->rows();

		if(isset($rows[$id]))
		{
			return $rows[$id];
		}

		foreach($rows as $row => $definition)
		{
			if(isset($definition['columns'][$id]))
			{
				return $definition['columns'][$id] + ['row' => $row];
			}
		}

		return null;
	}

	/**
	 * Move across the selected row of columns, to the column on one side.
	 *
	 * @param int $direction Negative for the column before, positive for the one after.
	 * @return bool Whether the selected row has columns; at either end the selection stays where it is.
	 */
	public function step(int $direction): bool
	{
		$columns = $this->rows()[$this->selected]['columns'] ?? null;

		if(!$columns || $direction === 0)
		{
			return false;
		}

		$ids = array_keys($columns);
		$index = (int)array_search($this->column, $ids, true);
		$next = max(0, min(count($ids) - 1, $index + ($direction <=> 0)));

		if($ids[$next] !== $this->column)
		{
			$this->column = $ids[$next];
			$this->columnOf[$this->selected] = $this->column;
		}

		return true;
	}

	/**
	 * Open the current root page and resolve its live values.
	 *
	 * @return void Marks the menu active without allocating rendering resources.
	 */
	public function open(): void
	{
		$this->isOpen = true;
		$this->refresh();
	}

	/**
	 * Leave editing and unwind submenus before closing.
	 *
	 * @return void Keeps valid live values and the root selection for the next opening.
	 */
	public function close(): void
	{
		$this->finishEdit();

		while($this->stack)
		{
			$this->back();
		}

		$this->isOpen = false;
	}

	/**
	 * Count open submenu levels.
	 *
	 * @return int Zero for the root page.
	 */
	public function depth(): int { return count($this->stack); }

	/**
	 * Evaluate a static or callable visibility/availability condition.
	 *
	 * @param mixed $condition Boolean value or callable receiving this menu.
	 * @return bool Current condition value.
	 */
	private function condition(mixed $condition): bool
	{
		return (bool)(is_callable($condition) ? $condition($this) : $condition);
	}

	/**
	 * Expose visible rows and generated Back/Retry actions for rendering and scripting.
	 *
	 * @return array<string,array<string,mixed>> Ordered resolved row metadata, keyed by ID.
	 */
	public function rows(): array
	{
		$rows = [];

		foreach($this->items as $id => $item)
		{
			if($this->condition($item['hidden'] ?? false))
			{
				continue;
			}

			$item['disabled'] = $this->condition($item['disabled'] ?? false)
				|| (($item['input'] ?? '') === 'select' && empty($item['options']));

			$item['label'] = $this->live($item['label']);

			if(isset($item['columns']))
			{
				$columns = [];

				foreach($item['columns'] as $column => $definition)
				{
					if($this->condition($definition['hidden'] ?? false))
					{
						continue;
					}

					$definition['label'] = $this->live($definition['label'] ?? $column);
					$definition['glyph'] = (string)$this->live($definition['glyph'] ?? '');
					$definition['disabled'] = $item['disabled'] || $this->condition($definition['disabled'] ?? false);
					$columns[$column] = $definition;
				}

				// A row whose columns are all hidden is not shown, and one whose columns are all disabled is disabled.
				if(!$columns)
				{
					continue;
				}

				$item['columns'] = $columns;
				$item['disabled'] = !in_array(false, array_column($columns, 'disabled'), true);
			}

			$rows[$id] = $item;
		}

		if($this->error !== null)
		{
			$rows['@retry'] = ['label' => 'Retry', 'disabled' => false];
		}

		if($this->stack)
		{
			$rows['@back'] = ['label' => 'Back', 'disabled' => false];
		}

		return $rows;
	}

	/**
	 * Poll a lazy page and refresh getters without firing setters during redraw.
	 *
	 * @return void Updates visible values and repairs selection after conditional row changes.
	 */
	public function refresh(): void
	{
		if($this->loading && $this->loader)
		{
			try
			{
				$items = ($this->loader)($this);

				if($items !== null)
				{
					$this->loading = false;
					$this->selected = null;
					$this->setItems($items);
				}
			}
			catch(\Throwable $error)
			{
				$this->loading = false;
				$this->error = $error->getMessage();
			}
		}

		foreach($this->items as $id => &$item)
		{
			if(isset($item['get']) && !($this->editor && $id === $this->selected))
			{
				$item['value'] = ($item['get'])();
			}

			foreach($item['columns'] ?? [] as &$column)
			{
				if(is_array($column) && isset($column['get']))
				{
					$column['value'] = ($column['get'])();
				}
			}

			unset($column);
		}

		unset($item);
		$rows = $this->rows();

		if($this->selected === null || !isset($rows[$this->selected]))
		{
			$this->finishEdit();
			$this->selected = array_key_first($rows);
			$this->column = null;
		}
		elseif($this->editor && $rows[$this->selected]['disabled'])
		{
			$this->editor = null;
		}

		$this->settleColumn($rows);
	}

	/**
	 * Read a current application value without formatting it for display.
	 *
	 * @param string $id Current page item ID.
	 * @return mixed Live or locally stored value; null for an absent item.
	 */
	public function value(string $id): mixed { return $this->items[$id]['value'] ?? null; }

	/**
	 * Select a visible row and finish any active field edit.
	 *
	 * @param string $id Stable ID of a visible row.
	 * @return bool True if selection changed to the requested visible row.
	 */
	public function select(string $id): bool
	{
		$rows = $this->rows();

		if(!isset($rows[$id]))
		{
			$row = $this->item($id)['row'] ?? null;

			if($row === null || ($row === $this->selected && $id === $this->column))
			{
				return false;
			}

			$this->finishEdit();
			$this->selected = $row;
			$this->column = $id;
			$this->settleColumn($rows);

			return true;
		}

		if($id === $this->selected)
		{
			return false;
		}

		$this->finishEdit();
		$this->selected = $id;
		$this->column = null;
		$this->settleColumn($rows);

		return true;
	}

	/**
	 * Move through visible rows, optionally clamping page jumps at the ends.
	 *
	 * @param int $distance Signed number of rows, with large values usable for Home/End.
	 * @param bool $wrap Wrap single-row navigation when true; page jumps use false.
	 * @return void Changes selection if at least one row is visible.
	 */
	public function move(int $distance, bool $wrap = true): void
	{
		$stops = $this->stops($this->rows());

		if(!$stops)
		{
			return;
		}

		$index = 0;

		foreach($stops as $i => [$row, $column])
		{
			if($row === $this->selected && ($column === null || $column === $this->column))
			{
				$index = $i;
				break;
			}
		}

		$next = $index + $distance;
		$next = $wrap
			? (($next % count($stops)) + count($stops)) % count($stops)
			: max(0, min(count($stops) - 1, $next));

		[$row, $column] = $stops[$next];
		$this->select($column ?? $row);
	}

	/**
	 * Execute an action, enter a submenu, begin editing, or toggle a choice.
	 *
	 * @return void Runs only enabled rows; generated navigation rows use the same command path.
	 */
	public function activate(): void
	{
		if($this->editor)
		{
			$this->finishEdit();

			return;
		}

		if($this->selected === '@back')
		{
			$this->back();

			return;
		}

		if($this->selected === '@retry')
		{
			$this->error = null;
			$this->loading = true;
			$this->refresh();

			return;
		}

		$item = $this->rows()[$this->selected] ?? null;

		if(isset($item['columns']))
		{
			$item = $this->column !== null ? ($item['columns'][$this->column] ?? null) : null;

			if($item && !$item['disabled'] && isset($item['callback']))
			{
				($item['callback'])($this, $this->column);
			}

			return;
		}

		if(!$item || $item['disabled'])
		{
			return;
		}

		$type = $item['input'] ?? '';

		if(in_array($type, ['string', 'number'], true))
		{
			$this->editor = new TextBuffer((string)$item['value']);

			return;
		}

		if(in_array($type, ['boolean', 'select'], true))
		{
			$this->adjust(1);

			return;
		}

		if(isset($item['text']))
		{
			$this->push();
			$this->title = $item['label'];
			$this->text = $item['text'];
			$this->text->first = 0;
			$this->setItems([]);

			return;
		}

		if(isset($item['children']))
		{
			$this->push();
			$this->title = $item['label'];
			$this->orientation = $item['orientation'] ?? self::VERTICAL;
			$this->items = [];
			$this->loader = is_callable($item['children']) ? $item['children'] : null;
			$this->loading = $this->loader !== null;

			if($this->loading)
			{
				$this->refresh();
			}
			else
			{
				$this->setItems($item['children']);
			}

			return;
		}

		if(isset($item['callback']))
		{
			($item['callback'])($this, $this->selected);
		}
	}

	/**
	 * Run a control by its region ID, as an accessible button or a scripted press does.
	 *
	 * @param string $id A visible row's ID, or `@text-up` or `@text-down` for a text page's scroll arrows.
	 * @return bool Whether the ID named a control on the current page; a disabled row is selected but does nothing.
	 */
	public function press(string $id): bool
	{
		if($this->text !== null && ($id === '@text-up' || $id === '@text-down'))
		{
			$this->text->scroll($id === '@text-up' ? -1 : 1);

			return true;
		}

		if($this->item($id) === null)
		{
			return false;
		}

		$this->select($id);
		$this->activate();

		return true;
	}

	/**
	 * Save the current page on the stack before entering a submenu or a text page.
	 *
	 * @return void Leaves the current page's state in place for the caller to replace.
	 */
	private function push(): void
	{
		$this->stack[] = [
			'items' => $this->items
			, 'selected' => $this->selected
			, 'column' => $this->column
			, 'columnOf' => $this->columnOf
			, 'title' => $this->title
			, 'scroll' => $this->scroll
			, 'orientation' => $this->orientation
			, 'loader' => $this->loader
			, 'text' => $this->text
		];

		$this->selected = null;
		$this->column = null;
		$this->columnOf = [];
		$this->scroll = 0;
		$this->orientation = self::VERTICAL;
		$this->loader = null;
		$this->loading = false;
		$this->error = null;
		$this->text = null;
	}

	/**
	 * Leave a field, return to its parent page, or close the root menu.
	 *
	 * @return void Restores parent selection and scroll while retaining static child values.
	 */
	public function back(): void
	{
		if($this->editor)
		{
			$this->finishEdit();

			return;
		}

		if(!$this->stack)
		{
			$this->isOpen = false;

			return;
		}

		$parent = array_pop($this->stack);

		if(is_array($parent['items'][$parent['selected']]['children'] ?? null))
		{
			$parent['items'][$parent['selected']]['children'] = $this->items;
		}

		$this->items = $parent['items'];
		$this->selected = $parent['selected'];
		$this->column = $parent['column'];
		$this->columnOf = $parent['columnOf'];
		$this->title = $parent['title'];
		$this->scroll = $parent['scroll'];
		$this->orientation = $parent['orientation'];
		$this->loader = $parent['loader'];
		$this->text = $parent['text'];

		$this->loading = false;
		$this->error = null;
		$this->refresh();
	}

	/**
	 * Validate and apply one edited value, calling its setter once per actual change.
	 *
	 * @param string $id Current page row ID.
	 * @param mixed $value Proposed boolean, number, string, or selection option.
	 * @return bool True if an enabled editable row accepted a changed value.
	 */
	public function setValue(string $id, mixed $value): bool
	{
		$item = $this->rows()[$id] ?? null;
		$type = $item['input'] ?? '';

		if(!$item || $item['disabled'] || !in_array($type, ['string', 'number', 'boolean', 'select'], true))
		{
			return false;
		}

		if($type === 'number')
		{
			if(!is_numeric($value) || !is_finite((float)$value))
			{
				return false;
			}

			$step = (float)($item['step'] ?? 1);
			$base = (float)($item['min'] ?? 0);
			$value = $base + round(((float)$value - $base) / $step) * $step;
			$value = max($item['min'] ?? -INF, min($item['max'] ?? INF, $value));

			if(!is_finite($value))
			{
				return false;
			}

			$value = (float)sprintf('%.14g', $value);
		}
		elseif($type === 'boolean')
		{
			$value = (bool)$value;
		}
		elseif($type === 'string')
		{
			$value = (new TextBuffer((string)$value))->text;
		}
		elseif(!in_array($value, $item['options'] ?? [], true))
		{
			return false;
		}

		if($value === $item['value'] || ($type === 'number' && $value == $item['value']))
		{
			return false;
		}

		if(isset($item['set']))
		{
			($item['set'])($value);
		}

		$this->items[$id]['value'] = $value;

		return true;
	}

	/**
	 * Adjust the selected numeric, boolean, or selection input.
	 *
	 * @param int $direction Positive for next/increase, negative for previous/decrease.
	 * @return void Applies the row's step or wraps its option list.
	 */
	public function adjust(int $direction): void
	{
		$item = $this->rows()[$this->selected] ?? null;

		if(!$item || $direction === 0 || $this->editor)
		{
			return;
		}

		$value = $item['value'] ?? null;

		switch($item['input'] ?? '')
		{
			case 'number':
				$value += ($direction <=> 0) * ($item['step'] ?? 1);
				break;
			case 'boolean':
				$value = !$value;
				break;
			case 'select':
				$options = array_values($item['options'] ?? []);

				if(!$options)
				{
					return;
				}

				$index = array_search($value, $options, true);
				$index = $index === false ? ($direction > 0 ? -1 : 0) : $index;

				$value = $options[($index + ($direction <=> 0) + count($options)) % count($options)];
				break;
			default: return;
		}

		$this->setValue($this->selected, $value);
	}

	/**
	 * Reset an enabled row using its callback or declared default.
	 *
	 * @return void Restores an editable value or invokes an action-specific reset callback.
	 */
	public function revert(): void
	{
		$item = $this->rows()[$this->selected] ?? null;

		if(!$item || $item['disabled'])
		{
			return;
		}

		if(isset($item['revert']))
		{
			$value = ($item['revert'])($this);
			$value = isset($item['get']) ? ($item['get'])() : ($value ?? $item['default'] ?? null);
		}
		else
		{
			$value = $item['default'] ?? null;
		}

		if($value !== null)
		{
			$this->setValue($this->selected, $value);
		}

		$this->editor = null;
	}

	/**
	 * Publish a valid committed buffer value without altering its draft spelling.
	 *
	 * @return void Ignores incomplete numeric drafts and uncommitted composition.
	 */
	public function applyEdit(): void
	{
		if($this->editor && $this->selected !== null)
		{
			$this->setValue($this->selected, $this->editor->text);
		}
	}

	/**
	 * End a field edit, retaining valid live changes and discarding any unfinished draft.
	 *
	 * @return void Releases the editing buffer and composition preview.
	 */
	public function finishEdit(): void
	{
		$this->applyEdit();
		$this->editor = null;
	}
}
