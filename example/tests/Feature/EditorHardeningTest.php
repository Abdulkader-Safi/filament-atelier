<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Safi\Atelier\BlockRegistry;
use Safi\Atelier\Blocks\ImageBlock;
use Safi\Atelier\Filament\Pages\MenuManager;
use Safi\Atelier\Filament\Pages\PageEditor;
use Safi\Atelier\Filament\Resources\PageResource\Pages\EditPageSettings;
use Safi\Atelier\Models\Page;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function () {
    actingAs(User::factory()->create());
    app(BlockRegistry::class)->register(ImageBlock::class);
    Storage::fake('public');

    $this->page = Page::create(['title' => 'Test page', 'draft_content' => []]);
    $this->page->setSlugs(['en' => 'test-page', 'ar' => 'test-page']);
});

it('refuses a file that is not a plain image', function (string $name, string $contents) {
    Livewire::test(PageEditor::class, ['record' => $this->page->getKey()])
        ->call('addBlock', 'image')
        ->set('data.image', [UploadedFile::fake()->createWithContent($name, $contents)]);

    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and($this->page->fresh()->draft()[0]['attributes']['image'] ?? null)->toBeEmpty();
})->with([
    'svg' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
    'html' => ['page.html', '<script>alert(1)</script>'],
    'php' => ['shell.php', '<?php echo 1;'],
]);

it('names a stored image after what it is, not what it was called', function () {
    Livewire::test(PageEditor::class, ['record' => $this->page->getKey()])
        ->call('addBlock', 'image')
        ->set('data.image', [UploadedFile::fake()->create('photo.php', 1, 'image/gif')]);

    expect(Storage::disk('public')->allFiles())->toHaveCount(1)
        ->and(Storage::disk('public')->allFiles()[0])->toEndWith('.gif');
});

it('applies the same rule to the share image', function () {
    Livewire::test(EditPageSettings::class, ['record' => $this->page->getKey()])
        ->fillForm(['seo.en.og_image' => [UploadedFile::fake()->create('photo.html', 1, 'image/gif')]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Storage::disk('public')->allFiles())->toHaveCount(1)
        ->and(Storage::disk('public')->allFiles()[0])->toEndWith('.gif');
});

it('refuses a tree sent by the browser', function (string $component, array $params) {
    Livewire::test($component, $params)->set('tree', [['id' => 'x']]);
})->with([
    'builder' => fn () => [PageEditor::class, ['record' => $this->page->getKey()]],
    'menus' => fn () => [MenuManager::class, []],
])->throws(CannotUpdateLockedPropertyException::class);

it('expires the preview the editor uses, without changing it on every render', function () {
    $this->travelTo(now()->setTime(12, 0));
    $url = fn () => Livewire::test(PageEditor::class, ['record' => $this->page->getKey()])->instance()->getPreviewUrlProperty();

    $first = $url();
    get($first)->assertOk();

    $this->travel(5)->minutes();
    expect($url())->toBe($first);

    $this->travel(2)->days();
    get($first)->assertForbidden();
});

it('refuses an old preview link that never expires', function () {
    get(URL::signedRoute('atelier.preview', ['page' => $this->page->getKey(), 'locale' => 'en'], absolute: false))
        ->assertForbidden();
});
