<?php

declare(strict_types=1);

namespace Safi\Atelier\Filament\Pages;

use Filament\Pages\Page as FilamentPage;
use Filament\Panel;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Safi\Atelier\Block;
use Safi\Atelier\BlockRegistry;
use Safi\Atelier\Filament\Resources\PageResource;
use Safi\Atelier\Models\Page;
use Safi\Atelier\PageResolver;
use Safi\Atelier\PageTypeRegistry;
use Safi\Atelier\SharedControls;

/**
 * The three-pane editor. Section list left, live preview centre, settings
 * right.
 *
 * The preview never renders here. It renders through the public layout in an
 * iframe, so the editor cannot accidentally become a second rendering path.
 */
class PageEditor extends FilamentPage
{
    protected string $view = 'atelier::filament.pages.page-editor';

    /** Full-screen shell instead of the panel chrome. The builder owns the viewport. */
    protected static string $layout = 'atelier::filament.layouts.editor';

    protected static bool $shouldRegisterNavigation = false;

    public Page $page;

    /** The working block tree. Mirrors draft_content. Locked: only the server writes it. */
    #[Locked]
    public array $tree = [];

    public ?string $selectedId = null;

    public string $locale = 'en';

    public string $width = 'desktop';

    /** Settings-pane state for the selected block, flattened to $locale. */
    public ?array $data = [];

    public static function getRoutePath(Panel $panel): string
    {
        return '/atelier/{record}';
    }

    public function mount(int|string $record): void
    {
        $this->page = Page::findOrFail($record);
        $this->tree = $this->page->draft();
        $this->locale = array_key_first(config('atelier.locales'));

        // Open on the section list, not on a section. The first thing an
        // editor wants is the shape of the page, not one block's fields.
        $this->closeInspector();
    }

    public function getTitle(): string
    {
        // Shield builds its permission labels by newing up every page class
        // without mounting it, so the record is not set yet.
        return isset($this->page) ? $this->page->title : __('filament-atelier::atelier.pages.page_editor.fallback_title');
    }

    /** The editor's own toolbar is the header. Filament's would just eat space. */
    public function getHeading(): string
    {
        return '';
    }

    // Schema ---------------------------------------------------------------

    public function form(Schema $schema): Schema
    {
        $block = $this->selectedBlock();

        return $schema
            ->components($block ? [
                ...$block->schema(),
                // The controls the block opted into, built once rather than
                // reimplemented per block.
                ...SharedControls::schema($block::supports()),
            ] : [])
            ->statePath('data');
    }

    /** Called by Livewire whenever a settings field changes. */
    public function updatedData(): void
    {
        $this->syncSelectedBlock();
    }

    /**
     * Livewire calls this at the end of every request, after any action has
     * run. It is the only hook that sees a form change made by a Filament
     * action rather than by the browser.
     *
     * updatedData() fires on a wire:model update and nothing else. A Filament
     * action writes component state directly on the server, so deleting a
     * repeater row, adding one or reordering them changed the form, left the
     * tree untouched, and the row came back on the next load. The same holds
     * for whatever actions a block's own schema brings with it, which is why
     * this catches them in one place rather than one hook per field.
     */
    public function dehydrate(): void
    {
        $this->syncSelectedBlock();
    }

    /**
     * Form state into the selected block, persisted only if it moved.
     *
     * That comparison is what makes this safe to run on every request. A
     * locale switch, a click on the section list or a plain re-render all
     * reach dehydrate() with nothing changed, and persisting there would
     * write the same tree back and fire a preview refresh for no reason.
     */
    protected function syncSelectedBlock(): void
    {
        $index = $this->selectedIndex();

        if ($index === null) {
            return;
        }

        $attributes = $this->mergeLocale(
            $this->tree[$index]['attributes'] ?? [],
            $this->dehydratedData(),
        );

        if ($attributes === ($this->tree[$index]['attributes'] ?? [])) {
            return;
        }

        $this->tree[$index]['attributes'] = $attributes;

        $this->persist();
    }

    // Section list ---------------------------------------------------------

    public function selectBlock(?string $id): void
    {
        $this->selectedId = $id;

        // The schema is built from the selected block, so the cached one is
        // stale the moment the selection changes.
        $this->rebuildForm();

        $this->form->fill($this->flattenLocale($this->selectedNode()['attributes'] ?? []));
    }

    /**
     * Filament caches a schema per name. Selecting a different block changes
     * which components the schema should have, so drop the cache first.
     */
    protected function rebuildForm(): void
    {
        unset($this->cachedSchemas['form']);
    }

    /** Back to the section list. The panel shows one thing at a time. */
    public function closeInspector(): void
    {
        $this->selectedId = null;
        $this->rebuildForm();
        $this->data = [];
    }

    public function addBlock(string $type): void
    {
        $block = $this->registry()->resolve($type);

        if (! $block) {
            return;
        }

        $id = 'b_'.Str::lower(Str::random(6));

        $this->tree[] = [
            'id' => $id,
            'type' => $type,
            'attributes' => $block::defaults(),
            'children' => [],
        ];

        $this->persist();
        $this->selectBlock($id);
    }

    public function duplicateBlock(string $id): void
    {
        $index = $this->indexOf($id);

        if ($index === null) {
            return;
        }

        $copy = $this->tree[$index];
        $copy['id'] = 'b_'.Str::lower(Str::random(6));

        array_splice($this->tree, $index + 1, 0, [$copy]);

        $this->persist();
        $this->selectBlock($copy['id']);
    }

    public function deleteBlock(string $id): void
    {
        $index = $this->indexOf($id);

        if ($index === null) {
            return;
        }

        array_splice($this->tree, $index, 1);

        $this->persist();

        if ($this->selectedId === $id) {
            $this->selectBlock($this->tree[0]['id'] ?? null);
        }
    }

    public function toggleHidden(string $id): void
    {
        $index = $this->indexOf($id);

        if ($index === null) {
            return;
        }

        $this->tree[$index]['hidden'] = ! ($this->tree[$index]['hidden'] ?? false);

        $this->persist();
    }

    /**
     * The whole order at once, from a drag.
     *
     * Rejects anything that is not a permutation of the ids already here, the
     * same guard the menu manager's reorder uses: a drag that resolved against
     * a stale DOM would otherwise drop or duplicate a section, and silently
     * losing a client's content to a mis-timed gesture is not a trade worth
     * making for a smoother animation.
     *
     * @param  array<int, string>  $ids
     */
    public function reorder(array $ids): void
    {
        $current = collect($this->tree)->pluck('id')->all();

        if (count($ids) !== count($current) || array_diff($current, $ids) !== []) {
            return;
        }

        $byId = collect($this->tree)->keyBy('id');

        $this->tree = collect($ids)->map(fn (string $id) => $byId[$id])->values()->all();

        $this->persist();
    }

    public function move(string $id, int $offset): void
    {
        $from = $this->indexOf($id);

        if ($from === null) {
            return;
        }

        $to = $from + $offset;

        if ($to < 0 || $to >= count($this->tree)) {
            return;
        }

        [$this->tree[$from], $this->tree[$to]] = [$this->tree[$to], $this->tree[$from]];

        $this->persist();
    }

    // Toolbar --------------------------------------------------------------

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;

        // Re-flatten the settings pane onto the new locale's values.
        $this->selectBlock($this->selectedId);

        // No persist() here: the tree hasn't changed, so there's nothing to
        // save. persist() also dispatches atelier-refresh, which fires a JS
        // fetch() at the same preview URL the iframe's src is already
        // navigating to (previewUrl includes the locale), a redundant
        // request that races the iframe's own load and can lose it.
    }

    public function setWidth(string $width): void
    {
        $this->width = $width;
    }

    public function publish(): void
    {
        $this->page->publish();
    }

    // Helpers --------------------------------------------------------------

    public function getPreviewUrlProperty(): string
    {
        // Expiry is counted from midnight, not from now. A new expiry is a new
        // URL, and a new URL on every render reloads the iframe and loses the
        // editor's scroll position. This way it changes once a day.
        return URL::temporarySignedRoute('atelier.preview', now()->startOfDay()->addDays(2), [
            'page' => $this->page->getKey(),
            'locale' => $this->locale,
        ], absolute: false);
    }

    /**
     * Every page, grouped for the Pages panel.
     *
     * Ordinary pages first, then each registered type under its own heading,
     * so a site with no page types sees one flat list and nothing new. The
     * page being edited is flagged rather than filtered out: the panel is a
     * map, and a map that hides where you are standing is a worse map.
     *
     * @return array<string, array<int, array{id: int|string, title: string, url: string, status: string, current: bool}>>
     */
    public function getPagesProperty(): array
    {
        $types = app(PageTypeRegistry::class)->all();

        $groups = [];

        $pagesLabel = __('filament-atelier::atelier.pages.page_editor.pages');

        foreach (Page::query()->orderBy('title')->get() as $page) {
            $type = $types[$page->type] ?? null;

            $groups[$type ? $type::pluralLabel() : $pagesLabel][] = [
                'id' => $page->getKey(),
                'title' => $page->title,
                'url' => static::getUrl(['record' => $page->getKey()]),
                'status' => $page->hasUnpublishedChanges() ? 'changed' : $page->status,
                'current' => $page->is($this->page),
            ];
        }

        // Pages first, then the types in the order they were registered, so
        // the panel matches the sidebar a client already knows.
        return array_filter([
            $pagesLabel => $groups[$pagesLabel] ?? [],
            ...collect($types)->mapWithKeys(fn (string $type) => [
                $type::pluralLabel() => $groups[$type::pluralLabel()] ?? [],
            ])->all(),
        ]);
    }

    /**
     * A link clicked inside the preview.
     *
     * A page on this site opens in the editor. Anything else, an external
     * link or one of the host app's own routes, opens in a new tab and leaves
     * the editor where it was: the preview iframe is a preview, and letting
     * it navigate itself is how the canvas ends up showing one page while the
     * section list describes another.
     *
     * Drafts resolve here even though the public route would 404 them, since
     * editing an unpublished page is the ordinary case in a builder.
     */
    public function openPath(string $href): void
    {
        $resolved = app(PageResolver::class)->forUrl($href);

        if ($resolved === null) {
            $this->dispatch('atelier-open-tab', href: $href);

            return;
        }

        $this->redirect(static::getUrl(['record' => $resolved['page']->getKey()]), navigate: true);
    }

    public function getSelectedSectionProperty(): ?array
    {
        if (! $this->selectedId) {
            return null;
        }

        return collect($this->sections)->firstWhere('id', $this->selectedId);
    }

    public function getBackUrlProperty(): string
    {
        return PageResource::getUrl('index');
    }

    /** Absolute and time-limited, because this one leaves the editor. */
    public function getShareUrlProperty(): string
    {
        return URL::temporarySignedRoute(
            'atelier.preview',
            now()->addMinutes((int) config('atelier.preview.link_expiry_minutes', 1440)),
            ['page' => $this->page->getKey(), 'locale' => $this->locale],
            absolute: false,
        );
    }

    public function getSectionsProperty(): array
    {
        return collect($this->tree)->map(function (array $node) {
            $block = $this->registry()->resolve($node['type'] ?? '');

            return [
                'id' => $node['id'],
                'label' => $this->rowLabel($node, $block),
                'type' => $block?->label() ?? $node['type'],
                'icon' => $block?->icon() ?? 'heroicon-o-question-mark-circle',
                'hidden' => $node['hidden'] ?? false,
            ];
        })->all();
    }

    /**
     * The section picker, narrowed to what this page's type allows.
     *
     * Only the picker narrows. A block already on the page keeps rendering
     * and keeps its settings pane after it leaves the type's list, because
     * dropping it would delete a client's content over an edit to a PHP array.
     */
    public function getPickerProperty(): array
    {
        $type = $this->page->pageType();
        $allowed = $type ? $type::blocks() : null;

        return collect($this->registry()->byCategory())
            ->map(fn (array $blocks) => collect($blocks)
                ->when($allowed !== null, fn ($blocks) => $blocks
                    ->filter(fn (string $class, string $type) => in_array($type, $allowed, true)))
                ->map(fn (string $class, string $type) => [
                    'type' => $type,
                    'label' => $class::label(),
                    'icon' => $class::icon(),
                ])->values()->all())
            ->filter(fn (array $blocks) => $blocks !== [])
            ->all();
    }

    /**
     * Label the row by the block's own heading where it has one. "Hero" three
     * times in a list tells the client nothing.
     */
    protected function rowLabel(array $node, ?Block $block): string
    {
        $heading = $node['attributes']['heading'] ?? null;

        if (is_array($heading)) {
            $heading = $heading[$this->locale] ?? reset($heading);
        }

        $heading = is_string($heading) ? trim(strip_tags($heading)) : '';

        return $heading !== ''
            ? Str::limit($heading, 40)
            : ($block?->label() ?? __('filament-atelier::atelier.pages.page_editor.section_fallback'));
    }

    protected function persist(): void
    {
        $this->page->update(['draft_content' => $this->tree]);

        $this->dispatch('atelier-refresh');
    }

    protected function registry(): BlockRegistry
    {
        return app(BlockRegistry::class);
    }

    protected function selectedBlock(): ?Block
    {
        $type = $this->selectedNode()['type'] ?? null;

        return $type ? $this->registry()->resolve($type) : null;
    }

    protected function selectedNode(): ?array
    {
        $index = $this->selectedIndex();

        return $index === null ? null : $this->tree[$index];
    }

    protected function selectedIndex(): ?int
    {
        return $this->selectedId ? $this->indexOf($this->selectedId) : null;
    }

    protected function indexOf(string $id): ?int
    {
        foreach ($this->tree as $index => $node) {
            if (($node['id'] ?? null) === $id) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The form's dehydrated state, not the raw Livewire property.
     *
     * Fields with a state cast (RichEditor being the one that bites) keep an
     * internal representation in $data that is not what should be stored.
     * Reading $data directly wrote TipTap JSON into the block tree, and the
     * Blade view then tried to echo an array. Dehydrating runs the casts, and
     * it only works because selectBlock() fills through the form rather than
     * assigning $data. The two have to stay a pair.
     * getState() would do it too, but it validates, and validating on every
     * keystroke is not what a live preview wants.
     */
    protected function dehydratedData(): array
    {
        // Seed with the raw state, the way getState() does, because
        // dehydrateState() transforms what is already there rather than
        // reading it out of the Livewire component itself.
        $state = ['data' => $this->data ?? []];

        // FileUpload moves the temporary upload onto the disk in this hook.
        // Skip it and an uploaded image dehydrates to nothing: the field says
        // "upload complete", the tree stores [], and the page shows no image.
        $this->form->callBeforeStateDehydrated($state);

        $this->form->dehydrateState($state);
        $this->form->mutateDehydratedState($state);

        return data_get($state, 'data') ?? [];
    }

    /** Per-locale maps down to plain values for the form. */
    protected function flattenLocale(array $attributes): array
    {
        foreach ($this->translatableKeys() as $key) {
            if (is_array($attributes[$key] ?? null)) {
                $attributes[$key] = $attributes[$key][$this->locale] ?? '';
            }
        }

        return $attributes;
    }

    /** Plain form values back into per-locale maps, leaving other locales alone. */
    protected function mergeLocale(array $stored, array $incoming): array
    {
        $translatable = $this->translatableKeys();

        foreach ($incoming as $key => $value) {
            if (in_array($key, $translatable, true)) {
                $map = is_array($stored[$key] ?? null) ? $stored[$key] : [];
                $map[$this->locale] = $value;
                $stored[$key] = $map;

                continue;
            }

            $stored[$key] = $value;
        }

        return $stored;
    }

    protected function translatableKeys(): array
    {
        $block = $this->selectedBlock();

        return $block ? $block::translatable() : [];
    }
}
